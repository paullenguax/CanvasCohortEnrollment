<?php
/*
Plugin Name: Canvas Cohort Enrollment
Plugin URI:  https://www.lenguax.com
Description: Connects WooCommerce purchases to Canvas LMS cohorts.
Version:     1.0
Author:      Your Name
Author URI:  https://www.lenguax.com
License:     GPL2
*/

// Safety & Setup
if (!defined('ABSPATH')) exit;

define('CCE_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('CCE_PLUGIN_URL', plugin_dir_url(__FILE__));

// Load text domain
add_action('init', function () {
    load_plugin_textdomain('canvas-cohort-enrollment', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// Admin settings
require_once CCE_PLUGIN_PATH . 'admin-settings.php';

// Activation/Deactivation
function cce_activate() {
    add_option('cce_canvas_api_key', '');
}
register_activation_hook(__FILE__, 'cce_activate');

function cce_deactivate() {
    delete_option('cce_canvas_api_key');
}
register_deactivation_hook(__FILE__, 'cce_deactivate');

// Enroll user after WooCommerce order completion
add_action('woocommerce_order_status_completed', 'cce_process_order_enrollment', 10, 1);

function cce_process_order_enrollment($order_id) {
    $order = wc_get_order($order_id);
    if (!$order) return;

    $email = $order->get_billing_email();
    $first_name = $order->get_billing_first_name();
    $last_name = $order->get_billing_last_name();
    $api_key = get_option('cce_canvas_api_key');

    foreach ($order->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        if (!$variation_id) continue;

        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        if (!$cohort_id) continue;

        $canvas_user_id = cce_get_canvas_user_id($email, $api_key);
        if (!$canvas_user_id) {
            $canvas_user_id = cce_create_canvas_user($email, $first_name, $last_name, $api_key);
        }

        if ($canvas_user_id) {
            $enrolled = cce_enroll_canvas_user_in_section($canvas_user_id, $cohort_id, $api_key, $email);
if ($enrolled) {
    $group_id = cce_get_or_create_canvas_group($cohort_id, $api_key);
    if ($group_id) {
        cce_add_user_to_canvas_group($canvas_user_id, $group_id, $api_key);
    }
}

            if ($enrolled) {
                cce_send_enrollment_email($email, $first_name, $cohort_id, $variation_id);
            }
        }
    }
}

// Canvas API: Get User
function cce_get_canvas_user_id($email, $api_key) {
    $url = 'https://courses.lenguax.com/api/v1/accounts/self/users?search_term=' . urlencode($email);
    $response = wp_remote_get($url, array('headers' => array('Authorization' => 'Bearer ' . $api_key)));

    if (is_wp_error($response)) return false;

    $body = json_decode(wp_remote_retrieve_body($response), true);
    return (!empty($body) && isset($body[0]['id'])) ? $body[0]['id'] : false;
}

// Canvas API: Create User
function cce_create_canvas_user($email, $first_name, $last_name, $api_key) {
    $url = 'https://courses.lenguax.com/api/v1/accounts/self/users';
    $body = array(
        'user' => array(
            'name' => $first_name . ' ' . $last_name,
            'short_name' => $first_name,
            'sortable_name' => $last_name . ', ' . $first_name
        ),
        'pseudonym' => array(
            'unique_id' => $email,
            'send_confirmation' => true,
            'password' => ''
        ),
        'communication_channel' => array(
            'type' => 'email',
            'address' => $email
        )
    );

    $response = wp_remote_post($url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body)
    ));

    if (is_wp_error($response)) return false;

    $body = json_decode(wp_remote_retrieve_body($response), true);
    return isset($body['id']) ? $body['id'] : false;
}

// Canvas API: Enroll in Section
function cce_enroll_canvas_user_in_section($user_id, $cohort_id, $api_key, $user_email) {
    // Step 1: Check if already enrolled
    $check_url = "https://courses.lenguax.com/api/v1/sections/$cohort_id/enrollments?user_id=$user_id";
    
    $check_response = wp_remote_get($check_url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key
        )
    ));

    if (!is_wp_error($check_response)) {
        $existing_enrollments = json_decode(wp_remote_retrieve_body($check_response), true);
        if (!empty($existing_enrollments)) {
            cce_log_enrollment($user_email, $user_id, $cohort_id, '👀 Already enrolled');
            return true;
        }
    }

    // Step 2: Proceed to enroll
    $enroll_url = "https://courses.lenguax.com/api/v1/sections/$cohort_id/enrollments";

    $body = array(
        'enrollment' => array(
            'user_id' => $user_id,
            'type' => 'StudentEnrollment',
            'enrollment_state' => 'active'
        )
    );

    $response = wp_remote_post($enroll_url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body)
    ));

    if (is_wp_error($response)) {
        cce_log_enrollment_with_notification($user_email, $user_id, $cohort_id, '❌ Failed to enroll (API Error)');
        return false;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code === 200 || $status_code === 201) {
        cce_log_enrollment_with_notification($user_email, $user_id, $cohort_id, '✅ Enrolled');
        return true;
    } else {
        cce_log_enrollment_with_notification($user_email, $user_id, $cohort_id, '❌ Failed - HTTP ' . $status_code);
        return false;
    }
}

// Admin Log Table
function cce_log_enrollment($user_email, $canvas_user_id, $cohort_id, $status) {
    $logs = get_option('cce_enrollment_log', array());
    $logs[] = array(
        'date' => current_time('mysql'),
        'email' => $user_email,
        'canvas_user_id' => $canvas_user_id,
        'cohort_id' => $cohort_id,
        'status' => $status
    );
    update_option('cce_enrollment_log', $logs);
}

add_action('admin_menu', function () {
    add_menu_page(
        'Canvas Enrollment Log',
        'Enrollment Log',
        'manage_options',
        'cce_enrollment_log',
        'cce_display_enrollment_log',
        'dashicons-list-view',
        110
    );
});

function cce_display_enrollment_log() {
    cce_display_enrollment_log_enhanced();
}

add_action('admin_init', function () {
    if (isset($_GET['cce_export_log']) && current_user_can('manage_options')) {
        $logs = get_option('cce_enrollment_log', array());

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="canvas-enrollment-log.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Date', 'User Email', 'Canvas User ID', 'Cohort ID', 'Status']);

        foreach ($logs as $log) {
            fputcsv($output, [
                $log['date'],
                $log['email'],
                $log['canvas_user_id'],
                $log['cohort_id'],
                $log['status']
            ]);
        }

        fclose($output);
        exit;
    }
});

// Confirmation Email (will be enhanced later)
function cce_send_enrollment_email($email, $first_name, $cohort_id, $variation_id = null, $custom_course_name = null) {
    // Use enhanced email system if available, otherwise fallback to simple
    if (function_exists('cce_send_enhanced_enrollment_email')) {
        return cce_send_enhanced_enrollment_email($email, $first_name, $cohort_id, $variation_id, 'welcome');
    }
    
    // Fallback to simple email
    $subject = "Welcome to Your Course!";
    $canvas_url = 'https://courses.lenguax.com/login/canvas';

    if ($custom_course_name) {
        $course_name = $custom_course_name;
    } elseif ($variation_id) {
        $course_name = get_the_title($variation_id);
    } else {
        $course_name = "your course";
    }

    $message = "<p>Hi $first_name,</p>";
    $message .= "<p>You have been enrolled in <strong>$course_name</strong>.</p>";
    $message .= '<p><strong>Login here:</strong> <a href="' . $canvas_url . '">' . $canvas_url . '</a></p>';
    $message .= "<p>Check your email for a Canvas invite if it's your first time.</p>";
    $message .= '<p>If you have any issues, contact <a href="mailto:admin@lenguax.com">admin@lenguax.com</a>.</p>';

    wp_mail($email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
}

function cce_render_manual_enroll_page() {
    ?>
    <div class="wrap">
        <h1>Manually Enroll a User in Canvas</h1>
        <form method="post">
            <table class="form-table">
                <tr>
                    <th><label for="cce_email">Email</label></th>
                    <td><input name="cce_email" type="email" required></td>
                </tr>
                <tr>
                    <th><label for="cce_first_name">First Name</label></th>
                    <td><input name="cce_first_name" type="text" required></td>
                </tr>
                <tr>
                    <th><label for="cce_last_name">Last Name</label></th>
                    <td><input name="cce_last_name" type="text" required></td>
                </tr>
                <tr>
                    <th><label for="cce_variation_id">Select Course Variation</label></th>
                    <td>
                        <select name="cce_variation_id" required>
                            <option value="">Select a course…</option>
                            <?php
                            $variations = get_posts(array(
                                'post_type' => 'product_variation',
                                'posts_per_page' => -1,
                                'post_status' => 'publish',
                                'meta_query' => array(
                                    array(
                                        'key' => 'canvas_cohort_id',
                                        'compare' => 'EXISTS'
                                    )
                                )
                            ));

                            $grouped = [];

                            foreach ($variations as $variation) {
                                $parent_id = wp_get_post_parent_id($variation->ID);
                                $parent_title = get_the_title($parent_id);
                                $variation_title = get_the_title($variation->ID);
                                $cohort_id = get_post_meta($variation->ID, 'canvas_cohort_id', true);
                                $grouped[$parent_title][] = [
                                    'id' => $variation->ID,
                                    'label' => "$variation_title (Cohort ID: $cohort_id)"
                                ];
                            }

                            foreach ($grouped as $product_name => $items) {
                                echo '<optgroup label="' . esc_attr($product_name) . '">';
                                foreach ($items as $item) {
                                    echo '<option value="' . esc_attr($item['id']) . '">' . esc_html($item['label']) . '</option>';
                                }
                                echo '</optgroup>';
                            }
                            ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th>Send Confirmation Email?</th>
                    <td><input type="checkbox" name="cce_send_email" value="1" checked> Yes</td>
                </tr>
            </table>
            <?php submit_button('Enroll User'); ?>
        </form>
    </div>
    <?php

    // Handle the form
    if (isset($_POST['cce_email'], $_POST['cce_first_name'], $_POST['cce_last_name'], $_POST['cce_variation_id'])) {
        $email = sanitize_email($_POST['cce_email']);
        $first_name = sanitize_text_field($_POST['cce_first_name']);
        $last_name = sanitize_text_field($_POST['cce_last_name']);
        $variation_id = absint($_POST['cce_variation_id']);
        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        $send_email = isset($_POST['cce_send_email']);

        if (!$variation_id || !$cohort_id) {
            return;
        }   

        $api_key = get_option('cce_canvas_api_key');
        $canvas_user_id = cce_get_canvas_user_id($email, $api_key);

        if (!$canvas_user_id) {
            $canvas_user_id = cce_create_canvas_user($email, $first_name, $last_name, $api_key);
        }

        if ($canvas_user_id) {
            $enrolled = cce_enroll_canvas_user_in_section($canvas_user_id, $cohort_id, $api_key, $email);
            $status = $enrolled ? '✅ Enrolled (Manual)' : '❌ Failed (Manual)';
            cce_log_enrollment($email, $canvas_user_id, $cohort_id, $status);

            if ($enrolled && $send_email) {
                cce_send_enrollment_email($email, $first_name, $cohort_id, $variation_id);
            }

            echo '<div class="notice notice-success is-dismissible"><p>User ' . esc_html($email) . ' processed. Status: ' . esc_html($status) . '</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>❌ Failed to create or find user in Canvas.</p></div>';
        }
    }
}

// Product variation field: Canvas Cohort ID
add_action('woocommerce_variation_options_pricing', function ($loop, $variation_data, $variation) {
    echo '<div class="options_group form-row form-row-full">';
    woocommerce_wp_text_input(array(
        'id' => 'canvas_cohort_id_' . $variation->ID,
        'label' => 'Canvas Cohort ID',
        'desc_tip' => true,
        'description' => 'Enter the Canvas Section ID for this variation.',
        'value' => get_post_meta($variation->ID, 'canvas_cohort_id', true)
    ));
    echo '</div>';
}, 10, 3);

add_action('woocommerce_save_product_variation', function ($variation_id, $i) {
    if (isset($_POST['canvas_cohort_id_' . $variation_id])) {
        update_post_meta($variation_id, 'canvas_cohort_id', sanitize_text_field($_POST['canvas_cohort_id_' . $variation_id]));
    }
}, 10, 2);

add_action('admin_init', function () {
    if (
        is_admin() &&
        isset($_GET['cce_resend_email']) &&
        $_GET['cce_resend_email'] === 'true' &&
        isset($_GET['email'], $_GET['cohort'], $_GET['canvas_user_id'])
    ) {
        $email = sanitize_email($_GET['email']);
        $cohort_id = sanitize_text_field($_GET['cohort']);
        $canvas_user_id = sanitize_text_field($_GET['canvas_user_id']);
        $first_name = sanitize_text_field($_GET['first_name']);

        cce_send_enrollment_email($email, $first_name, $cohort_id);

        add_action('admin_notices', function () use ($email) {
            echo '<div class="notice notice-success is-dismissible"><p>Email resent to ' . esc_html($email) . '.</p></div>';
        });
    }
});

add_action('admin_menu', function () {
    add_menu_page(
        'Manual Canvas Enrollment',
        'Manual Enroll',
        'manage_options',
        'cce_manual_enroll',
        'cce_render_manual_enroll_page',
        'dashicons-admin-users',
        111
    );
});

// ==============================================
// NEW FEATURES: DASHBOARD WIDGET, EMAIL NOTIFICATIONS, UNENROLL, DATA CLEANUP
// ==============================================

// 1. ADMIN DASHBOARD WIDGET
add_action('wp_dashboard_setup', 'cce_add_dashboard_widget');

function cce_add_dashboard_widget() {
    wp_add_dashboard_widget(
        'cce_enrollment_widget',
        '🎓 Canvas Enrollments',
        'cce_dashboard_widget_content'
    );
}

function cce_dashboard_widget_content() {
    $logs = get_option('cce_enrollment_log', array());
    $recent_logs = array_slice(array_reverse($logs), 0, 10);
    
    $total_enrollments = count($logs);
    $successful = count(array_filter($logs, function($log) {
        return strpos($log['status'], '✅') !== false;
    }));
    $failed = count(array_filter($logs, function($log) {
        return strpos($log['status'], '❌') !== false;
    }));
    $today = current_time('Y-m-d');
    $today_enrollments = count(array_filter($logs, function($log) use ($today) {
        return strpos($log['date'], $today) === 0;
    }));

    echo '<div style="display: flex; gap: 15px; margin-bottom: 15px;">';
    echo '<div style="text-align: center;"><strong>' . $total_enrollments . '</strong><br><small>Total</small></div>';
    echo '<div style="text-align: center;"><strong style="color: green;">' . $successful . '</strong><br><small>Success</small></div>';
    echo '<div style="text-align: center;"><strong style="color: red;">' . $failed . '</strong><br><small>Failed</small></div>';
    echo '<div style="text-align: center;"><strong>' . $today_enrollments . '</strong><br><small>Today</small></div>';
    echo '</div>';

    if (!empty($recent_logs)) {
        echo '<h4>Recent Activity:</h4>';
        echo '<ul style="margin: 0; max-height: 200px; overflow-y: auto;">';
        foreach ($recent_logs as $log) {
            $time = date('M j, g:i A', strtotime($log['date']));
            echo '<li style="margin-bottom: 5px; font-size: 12px;">';
            echo '<strong>' . esc_html($log['status']) . '</strong> ';
            echo esc_html($log['email']) . ' ';
            echo '<span style="color: #666;">(' . $time . ')</span>';
            echo '</li>';
        }
        echo '</ul>';
    } else {
        echo '<p>No enrollments yet.</p>';
    }
    
    echo '<p style="margin-top: 15px;">';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log') . '" class="button button-small">View Full Log</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_manual_enroll') . '" class="button button-small">Manual Enroll</a>';
    echo '</p>';
}

// 2. EMAIL NOTIFICATIONS FOR ADMINS
add_action('admin_init', 'cce_register_notification_settings');

function cce_register_notification_settings() {
    register_setting('cce_settings_group', 'cce_admin_notifications');
    register_setting('cce_settings_group', 'cce_notification_email');
    
    add_settings_field(
        'cce_admin_notifications',
        'Admin Email Notifications',
        'cce_admin_notifications_callback',
        'cce_settings',
        'cce_api_settings'
    );
    
    add_settings_field(
        'cce_notification_email',
        'Notification Email Address',
        'cce_notification_email_callback',
        'cce_settings',
        'cce_api_settings'
    );
}

function cce_admin_notifications_callback() {
    $enabled = get_option('cce_admin_notifications', 1);
    echo '<label><input type="checkbox" name="cce_admin_notifications" value="1" ' . checked($enabled, 1, false) . '> Send email alerts for failed enrollments</label>';
}

function cce_notification_email_callback() {
    $email = get_option('cce_notification_email', get_option('admin_email'));
    echo '<input type="email" name="cce_notification_email" value="' . esc_attr($email) . '" size="30" />';
    echo '<p class="description">Leave blank to use site admin email</p>';
}

function cce_log_enrollment_with_notification($user_email, $canvas_user_id, $cohort_id, $status) {
    cce_log_enrollment($user_email, $canvas_user_id, $cohort_id, $status);
    
    if (strpos($status, '❌') !== false && get_option('cce_admin_notifications', 1)) {
        cce_send_admin_notification($user_email, $canvas_user_id, $cohort_id, $status);
    }
}

function cce_send_admin_notification($user_email, $canvas_user_id, $cohort_id, $status) {
    $admin_email = get_option('cce_notification_email', get_option('admin_email'));
    
    $subject = '🚨 Canvas Enrollment Failed - ' . $user_email;
    
    $message = "<h3>Canvas Enrollment Failure</h3>";
    $message .= "<p><strong>User:</strong> $user_email</p>";
    $message .= "<p><strong>Canvas User ID:</strong> $canvas_user_id</p>";
    $message .= "<p><strong>Cohort ID:</strong> $cohort_id</p>";
    $message .= "<p><strong>Status:</strong> $status</p>";
    $message .= "<p><strong>Time:</strong> " . current_time('mysql') . "</p>";
    $message .= "<hr>";
    $message .= "<p><a href='" . admin_url('admin.php?page=cce_enrollment_log') . "'>View Enrollment Log</a></p>";
    $message .= "<p><a href='" . admin_url('admin.php?page=cce_manual_enroll') . "'>Manual Enrollment</a></p>";
    
    wp_mail($admin_email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
}

// 3. MANUAL UNENROLL BUTTONS & ENHANCED LOG
function cce_display_enrollment_log_enhanced() {
    $logs = get_option('cce_enrollment_log', array());

    echo '<div class="wrap"><h1>Canvas Enrollment Log</h1>';
    
    echo '<p style="margin-bottom: 20px;">';
    echo '<a href="' . esc_url(admin_url('admin.php?page=cce_enrollment_log&cce_export_log=1')) . '" class="button button-secondary">📥 Download CSV</a> ';
    echo '<a href="' . esc_url(admin_url('admin.php?page=cce_enrollment_log&cce_clear_log=1')) . '" class="button button-secondary" onclick="return confirm(\'Are you sure you want to clear all logs?\')">🗑️ Clear All Logs</a>';
    echo '</p>';
    
    echo '<div style="background: #f1f1f1; padding: 10px; margin-bottom: 15px; border-radius: 4px;">';
    echo '<strong>Quick Filters:</strong> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log') . '" class="button button-small">All</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=success') . '" class="button button-small">✅ Success Only</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=failed') . '" class="button button-small">❌ Failed Only</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=today') . '" class="button button-small">📅 Today</a>';
    echo '</div>';

    $filtered_logs = $logs;
    if (isset($_GET['filter'])) {
        switch ($_GET['filter']) {
            case 'success':
                $filtered_logs = array_filter($logs, function($log) {
                    return strpos($log['status'], '✅') !== false;
                });
                break;
            case 'failed':
                $filtered_logs = array_filter($logs, function($log) {
                    return strpos($log['status'], '❌') !== false;
                });
                break;
            case 'today':
                $today = current_time('Y-m-d');
                $filtered_logs = array_filter($logs, function($log) use ($today) {
                    return strpos($log['date'], $today) === 0;
                });
                break;
        }
    }

    echo '<table class="widefat striped"><thead><tr>';
    echo '<th>Date</th><th>User Email</th><th>Canvas User ID</th><th>Cohort ID</th><th>Status</th><th>Actions</th>';
    echo '</tr></thead><tbody>';

    if (!empty($filtered_logs)) {
        foreach (array_reverse($filtered_logs) as $log) {
            $is_enrolled = (strpos($log['status'], '✅') !== false && strpos($log['status'], 'Unenrolled') === false);
            
            echo '<tr>';
            echo '<td>' . esc_html(date('M j, Y g:i A', strtotime($log['date']))) . '</td>';
            echo '<td>' . esc_html($log['email']) . '</td>';
            echo '<td>' . esc_html($log['canvas_user_id']) . '</td>';
            echo '<td>' . esc_html($log['cohort_id']) . '</td>';
            echo '<td>' . esc_html($log['status']) . '</td>';
            echo '<td style="white-space: nowrap;">';
            
            $resend_url = add_query_arg(array(
                'page' => 'cce_enrollment_log',
                'cce_resend_email' => 'true',
                'email' => urlencode($log['email']),
                'cohort' => urlencode($log['cohort_id']),
                'canvas_user_id' => urlencode($log['canvas_user_id']),
                'first_name' => urlencode(explode('@', $log['email'])[0])
            ), admin_url('admin.php'));
            
            echo '<a href="' . esc_url($resend_url) . '" class="button button-small">📧 Resend Email</a> ';
            
            if ($is_enrolled) {
                $unenroll_url = add_query_arg(array(
                    'page' => 'cce_enrollment_log',
                    'cce_manual_unenroll' => 'true',
                    'email' => urlencode($log['email']),
                    'cohort' => urlencode($log['cohort_id']),
                    'canvas_user_id' => urlencode($log['canvas_user_id'])
                ), admin_url('admin.php'));
                
                echo '<a href="' . esc_url($unenroll_url) . '" class="button button-small" style="background: #dc3545; border-color: #dc3545; color: white;" onclick="return confirm(\'Are you sure you want to unenroll this user?\')">🚫 Unenroll</a>';
            }
            
            echo '</td></tr>';
        }
    } else {
        echo '<tr><td colspan="6">No enrollments found.</td></tr>';
    }

    echo '</tbody></table>';
    
    $total_filtered = count($filtered_logs);
    $total_all = count($logs);
    echo '<p style="margin-top: 15px;"><em>Showing ' . $total_filtered . ' of ' . $total_all . ' total enrollments.</em></p>';
    
    echo '</div>';
}

// Handle manual unenrollment
add_action('admin_init', function () {
    if (
        is_admin() &&
        isset($_GET['cce_manual_unenroll']) &&
        $_GET['cce_manual_unenroll'] === 'true' &&
        isset($_GET['email'], $_GET['cohort'], $_GET['canvas_user_id']) &&
        current_user_can('manage_options')
    ) {
        $email = sanitize_email($_GET['email']);
        $cohort_id = sanitize_text_field($_GET['cohort']);
        $canvas_user_id = sanitize_text_field($_GET['canvas_user_id']);
        $api_key = get_option('cce_canvas_api_key');

        if (cce_unenroll_canvas_user($canvas_user_id, $cohort_id, $api_key, $email, 'Manual Admin')) {
            add_action('admin_notices', function () use ($email) {
                echo '<div class="notice notice-success is-dismissible"><p>✅ Successfully unenrolled ' . esc_html($email) . '</p></div>';
            });
        } else {
            add_action('admin_notices', function () use ($email) {
                echo '<div class="notice notice-error is-dismissible"><p>❌ Failed to unenroll ' . esc_html($email) . '</p></div>';
            });
        }
    }
});

// Unenroll function
function cce_unenroll_canvas_user($user_id, $cohort_id, $api_key, $user_email, $reason = 'Manual') {
    $check_url = "https://courses.lenguax.com/api/v1/sections/$cohort_id/enrollments?user_id=$user_id";
    
    $response = wp_remote_get($check_url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key)
    ));

    if (is_wp_error($response)) {
        cce_log_enrollment($user_email, $user_id, $cohort_id, "❌ Failed to check enrollment ($reason)");
        return false;
    }

    $enrollments = json_decode(wp_remote_retrieve_body($response), true);
    if (empty($enrollments)) {
        cce_log_enrollment($user_email, $user_id, $cohort_id, "👀 Not enrolled ($reason)");
        return true;
    }

    $enrollment_id = $enrollments[0]['id'];
    $deactivate_url = "https://courses.lenguax.com/api/v1/sections/$cohort_id/enrollments/$enrollment_id";

    $deactivate_response = wp_remote_request($deactivate_url, array(
        'method' => 'PUT',
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode(array(
            'enrollment' => array(
                'enrollment_state' => 'inactive'
            )
        ))
    ));

    if (is_wp_error($deactivate_response)) {
        cce_log_enrollment($user_email, $user_id, $cohort_id, "❌ Failed to unenroll ($reason)");
        return false;
    }

    $status_code = wp_remote_retrieve_response_code($deactivate_response);
    if ($status_code === 200) {
        cce_log_enrollment($user_email, $user_id, $cohort_id, "🚫 Unenrolled ($reason)");
        return true;
    } else {
        cce_log_enrollment($user_email, $user_id, $cohort_id, "❌ Failed unenroll - HTTP $status_code ($reason)");
        return false;
    }
}

// 4. DATA CLEANUP TOOLS
add_action('admin_init', function () {
    if (
        is_admin() &&
        isset($_GET['cce_clear_log']) &&
        $_GET['cce_clear_log'] === '1' &&
        current_user_can('manage_options')
    ) {
        delete_option('cce_enrollment_log');
        
        add_action('admin_notices', function () {
            echo '<div class="notice notice-success is-dismissible"><p>🗑️ All enrollment logs cleared successfully!</p></div>';
        });
    }
});

add_action('admin_menu', function () {
    add_submenu_page(
        'cce_settings',
        'Data Cleanup',
        'Data Cleanup',
        'manage_options',
        'cce_data_cleanup',
        'cce_render_cleanup_page'
    );
});

function cce_render_cleanup_page() {
    $logs = get_option('cce_enrollment_log', array());
    $log_count = count($logs);
    
    ?>
    <div class="wrap">
        <h1>🧹 Data Cleanup Tools</h1>
        <p>Use these tools to clean up test data and manage your Canvas enrollment records.</p>
        
        <div class="card" style="max-width: 600px;">
            <h2>Enrollment Logs</h2>
            <p>Current log entries: <strong><?php echo $log_count; ?></strong></p>
            
            <?php if ($log_count > 0): ?>
                <form method="post" style="margin-bottom: 15px;">
                    <input type="hidden" name="cce_cleanup_action" value="clear_logs">
                    <button type="submit" class="button button-secondary" onclick="return confirm('This will permanently delete all enrollment logs. Are you sure?')">
                        🗑️ Clear All Logs
                    </button>
                </form>
                
                <form method="post" style="margin-bottom: 15px;">
                    <input type="hidden" name="cce_cleanup_action" value="clear_test_logs">
                    <label>
                        <input type="checkbox" name="confirm_test_cleanup" required>
                        Clear logs containing test emails (gmail.com, test, demo, example)
                    </label><br>
                    <button type="submit" class="button button-secondary" style="margin-top: 10px;">
                        🧪 Clear Test Data Only
                    </button>
                </form>
                
                <form method="post" style="margin-bottom: 15px;">
                    <label for="days_old">Clear logs older than:</label>
                    <input type="number" name="days_old" value="30" min="1" max="365" style="width: 60px;"> days
                    <input type="hidden" name="cce_cleanup_action" value="clear_old_logs">
                    <button type="submit" class="button button-secondary">📅 Clear Old Logs</button>
                </form>
            <?php else: ?>
                <p><em>No logs to clean up.</em></p>
            <?php endif; ?>
        </div>
        
        <div class="card" style="max-width: 600px; margin-top: 20px;">
            <h2>Database Cleanup</h2>
            <p>Clean up WordPress database entries created by this plugin.</p>
            
            <form method="post" style="margin-bottom: 15px;">
                <input type="hidden" name="cce_cleanup_action" value="reset_settings">
                <label>
                    <input type="checkbox" name="confirm_reset" required>
                    Reset all plugin settings (API key, notification preferences)
                </label><br>
                <button type="submit" class="button button-secondary" style="margin-top: 10px;" onclick="return confirm('This will reset all plugin settings. Are you sure?')">
                    ⚙️ Reset Settings
                </button>
            </form>
        </div>
        
        <div class="card" style="max-width: 600px; margin-top: 20px;">
            <h2>Export Before Cleanup</h2>
            <p>Always export your data before performing cleanup operations.</p>
            <a href="<?php echo esc_url(admin_url('admin.php?page=cce_enrollment_log&cce_export_log=1')); ?>" class="button button-primary">
                📥 Export All Logs to CSV
            </a>
        </div>
    </div>
    <?php
}

// Handle cleanup actions
add_action('admin_init', function () {
    if (
        is_admin() &&
        isset($_POST['cce_cleanup_action']) &&
        current_user_can('manage_options')
    ) {
        $action = sanitize_text_field($_POST['cce_cleanup_action']);
        
        switch ($action) {
            case 'clear_logs':
                delete_option('cce_enrollment_log');
                add_action('admin_notices', function () {
                    echo '<div class="notice notice-success is-dismissible"><p>✅ All enrollment logs cleared!</p></div>';
                });
                break;
                
            case 'clear_test_logs':
                if (isset($_POST['confirm_test_cleanup'])) {
                    $logs = get_option('cce_enrollment_log', array());
                    $test_patterns = ['gmail.com', 'test', 'demo', 'example', '@test.', 'tempmail', '10minutemail'];
                    
                    $cleaned_logs = array_filter($logs, function($log) use ($test_patterns) {
                        $email = strtolower($log['email']);
                        foreach ($test_patterns as $pattern) {
                            if (strpos($email, $pattern) !== false) {
                                return false; // Remove this log
                            }
                        }
                        return true; // Keep this log
                    });
                    
                    $removed_count = count($logs) - count($cleaned_logs);
                    update_option('cce_enrollment_log', array_values($cleaned_logs));
                    
                    add_action('admin_notices', function () use ($removed_count) {
                        echo '<div class="notice notice-success is-dismissible"><p>✅ Removed ' . $removed_count . ' test log entries!</p></div>';
                    });
                }
                break;
                
            case 'clear_old_logs':
                $days = absint($_POST['days_old']);
                if ($days > 0) {
                    $logs = get_option('cce_enrollment_log', array());
                    $cutoff_date = date('Y-m-d H:i:s', strtotime("-$days days"));
                    
                    $recent_logs = array_filter($logs, function($log) use ($cutoff_date) {
                        return $log['date'] >= $cutoff_date;
                    });
                    
                    $removed_count = count($logs) - count($recent_logs);
                    update_option('cce_enrollment_log', array_values($recent_logs));
                    
                    add_action('admin_notices', function () use ($removed_count, $days) {
                        echo '<div class="notice notice-success is-dismissible"><p>✅ Removed ' . $removed_count . ' logs older than ' . $days . ' days!</p></div>';
                    });
                }
                break;
                
            case 'reset_settings':
                if (isset($_POST['confirm_reset'])) {
                    delete_option('cce_canvas_api_key');
                    delete_option('cce_admin_notifications');
                    delete_option('cce_notification_email');
                    
                    add_action('admin_notices', function () {
                        echo '<div class="notice notice-success is-dismissible"><p>✅ All plugin settings reset!</p></div>';
                    });
                }
                break;
        }
    }
});

// ==============================================
// ENHANCED EMAIL SYSTEM WITH TEMPLATES
// ==============================================

add_action('admin_init', 'cce_register_email_settings');

function cce_register_email_settings() {
    register_setting('cce_settings_group', 'cce_welcome_email_subject');
    register_setting('cce_settings_group', 'cce_welcome_email_template');
    register_setting('cce_settings_group', 'cce_warning_email_subject');
    register_setting('cce_settings_group', 'cce_warning_email_template');
    register_setting('cce_settings_group', 'cce_unenroll_email_subject');
    register_setting('cce_settings_group', 'cce_unenroll_email_template');
    register_setting('cce_settings_group', 'cce_email_from_name');
    register_setting('cce_settings_group', 'cce_email_from_address');
    
    add_settings_section(
        'cce_email_settings',
        'Email Templates',
        'cce_email_settings_description',
        'cce_settings'
    );
    
    add_settings_field('cce_email_from_name', 'From Name', 'cce_email_from_name_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_email_from_address', 'From Email', 'cce_email_from_address_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_welcome_email_subject', 'Welcome Email Subject', 'cce_welcome_subject_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_welcome_email_template', 'Welcome Email Template', 'cce_welcome_template_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_warning_email_subject', 'Access Warning Subject', 'cce_warning_subject_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_warning_email_template', 'Access Warning Template', 'cce_warning_template_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_unenroll_email_subject', 'Unenrollment Subject', 'cce_unenroll_subject_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_unenroll_email_template', 'Unenrollment Template', 'cce_unenroll_template_callback', 'cce_settings', 'cce_email_settings');
}

function cce_email_settings_description() {
    echo '<p>Customize email templates sent to students. Use placeholders like {first_name}, {course_name}, {canvas_url}, etc.</p>';
    echo '<p><strong>Available Placeholders:</strong> {first_name}, {last_name}, {email}, {course_name}, {canvas_url}, {cohort_id}, {site_name}, {support_email}, {expires_date}, {days_remaining}</p>';
}

function cce_email_from_name_callback() {
    $value = get_option('cce_email_from_name', get_bloginfo('name'));
    echo '<input type="text" name="cce_email_from_name" value="' . esc_attr($value) . '" size="30" />';
}

function cce_email_from_address_callback() {
    $value = get_option('cce_email_from_address', 'admin@lenguax.com');
    echo '<input type="email" name="cce_email_from_address" value="' . esc_attr($value) . '" size="30" />';
}

function cce_welcome_subject_callback() {
    $value = get_option('cce_welcome_email_subject', 'Welcome to {course_name}! 🎓');
    echo '<input type="text" name="cce_welcome_email_subject" value="' . esc_attr($value) . '" size="50" />';
}

function cce_welcome_template_callback() {
    $default = 'Hi {first_name},

🎉 Welcome to {course_name}!

You have been successfully enrolled and can start learning immediately.

🚀 Access Your Course:
{canvas_url}

📚 What\'s Next:
• Check your email for Canvas login instructions (if it\'s your first time)
• Complete your profile setup
• Start with the course introduction

💡 Need Help?
• Email: {support_email}
• Course Support: Available 24/7

Happy learning!

The {site_name} Team';

    $value = get_option('cce_welcome_email_template', $default);
    echo '<textarea name="cce_welcome_email_template" rows="15" cols="80">' . esc_textarea($value) . '</textarea>';
    echo '<p class="description">HTML and plain text supported. Use {placeholders} for dynamic content.</p>';
}

function cce_warning_subject_callback() {
    $value = get_option('cce_warning_email_subject', '⚠️ Your Course Access Expires Soon');
    echo '<input type="text" name="cce_warning_email_subject" value="' . esc_attr($value) . '" size="50" />';
}

function cce_warning_template_callback() {
    $default = 'Hi {first_name},

⚠️ Important Notice About Your Course Access

Your access to {course_name} will expire on {expires_date}.

⏰ You have {days_remaining} days remaining to:
• Complete any outstanding coursework
• Download materials you need
• Contact us with any questions

🚀 Access Your Course Now:
{canvas_url}

❓ Questions or Need an Extension?
Contact us immediately: {support_email}

Don\'t wait - secure your progress today!

The {site_name} Team';

    $value = get_option('cce_warning_email_template', $default);
    echo '<textarea name="cce_warning_email_template" rows="12" cols="80">' . esc_textarea($value) . '</textarea>';
}

function cce_unenroll_subject_callback() {
    $value = get_option('cce_unenroll_email_subject', 'Course Access Removed - {course_name}');
    echo '<input type="text" name="cce_unenroll_email_subject" value="' . esc_attr($value) . '" size="50" />';
}

function cce_unenroll_template_callback() {
    $default = 'Hi {first_name},

Your access to {course_name} has been removed from your account.

📋 Course Details:
• Course: {course_name}
• Cohort ID: {cohort_id}
• Removed: Today

❓ Questions About This Change?
If you believe this is an error or have questions, please contact us immediately:
{support_email}

Thank you for being part of {site_name}.

The {site_name} Team';

    $value = get_option('cce_unenroll_email_template', $default);
    echo '<textarea name="cce_unenroll_email_template" rows="12" cols="80">' . esc_textarea($value) . '</textarea>';
}

// Enhanced email sending function
function cce_send_enhanced_enrollment_email($email, $first_name, $cohort_id, $variation_id = null, $template_type = 'welcome') {
    $course_info = cce_get_course_info_for_email($cohort_id, $variation_id);
    
    $placeholders = array(
        '{first_name}' => $first_name,
        '{last_name}' => cce_get_last_name_from_email($email),
        '{email}' => $email,
        '{course_name}' => $course_info['course_name'],
        '{canvas_url}' => $course_info['canvas_url'],
        '{cohort_id}' => $cohort_id,
        '{site_name}' => get_bloginfo('name'),
        '{support_email}' => get_option('cce_email_from_address', 'admin@lenguax.com'),
        '{expires_date}' => '',
        '{days_remaining}' => ''
    );
    
    switch ($template_type) {
        case 'welcome':
            $subject_template = get_option('cce_welcome_email_subject', 'Welcome to {course_name}! 🎓');
            $body_template = get_option('cce_welcome_email_template', '');
            break;
        case 'warning':
            $subject_template = get_option('cce_warning_email_subject', '⚠️ Your Course Access Expires Soon');
            $body_template = get_option('cce_warning_email_template', '');
            break;
        case 'unenroll':
            $subject_template = get_option('cce_unenroll_email_subject', 'Course Access Removed - {course_name}');
            $body_template = get_option('cce_unenroll_email_template', '');
            break;
        default:
            return false;
    }
    
    $subject = str_replace(array_keys($placeholders), array_values($placeholders), $subject_template);
    $message = str_replace(array_keys($placeholders), array_values($placeholders), $body_template);
    
    if (strpos($message, '<') === false) {
        $message = nl2br(esc_html($message));
    }
    
    add_filter('wp_mail_from', 'cce_custom_mail_from');
    add_filter('wp_mail_from_name', 'cce_custom_mail_from_name');
    
    $headers = array('Content-Type: text/html; charset=UTF-8');
    $result = wp_mail($email, $subject, cce_get_email_wrapper($message), $headers);
    
    remove_filter('wp_mail_from', 'cce_custom_mail_from');
    remove_filter('wp_mail_from_name', 'cce_custom_mail_from_name');
    
    error_log("📧 Subject: " . $subject);
    error_log("📧 Message Preview: " . $message);

    return $result;
}

function cce_custom_mail_from($from_email) {
    return get_option('cce_email_from_address', 'admin@lenguax.com');
}

function cce_custom_mail_from_name($from_name) {
    return get_option('cce_email_from_name', get_bloginfo('name'));
}

function cce_get_course_info_for_email($cohort_id, $variation_id = null) {
    $course_name = 'Your Course';
    $canvas_url = 'https://courses.lenguax.com/login/canvas';
    
    if ($variation_id) {
        $parent_id = wp_get_post_parent_id($variation_id);
        $course_name = get_the_title($parent_id);
        $variation_name = get_the_title($variation_id);
        if ($variation_name && $variation_name !== 'Auto Draft') {
            $course_name .= ' - ' . $variation_name;
        }
    } else {
        $variations = get_posts(array(
            'post_type' => 'product_variation',
            'meta_query' => array(
                array(
                    'key' => 'canvas_cohort_id',
                    'value' => $cohort_id,
                    'compare' => '='
                )
            )
        ));
        
        if (!empty($variations)) {
            $variation = $variations[0];
            $parent_id = wp_get_post_parent_id($variation->ID);
            $course_name = get_the_title($parent_id);
        }
    }
    
    return array(
        'course_name' => $course_name,
        'canvas_url' => $canvas_url
    );
}

function cce_get_last_name_from_email($email) {
    $parts = explode('@', $email);
    $username = $parts[0];
    
    if (strpos($username, '.') !== false) {
        $name_parts = explode('.', $username);
        return ucfirst(end($name_parts));
    }
    
    return '';
}

function cce_get_email_wrapper($content) {
    $site_name = get_bloginfo('name');
    $site_url = home_url();
    
    return '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>Email from ' . esc_html($site_name) . '</title>
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .email-container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .email-header { text-align: center; border-bottom: 2px solid #007cba; padding-bottom: 20px; margin-bottom: 20px; }
            .email-content { padding: 20px 0; }
            .email-footer { text-align: center; border-top: 1px solid #ddd; padding-top: 20px; margin-top: 20px; font-size: 12px; color: #666; }
            .button { display: inline-block; padding: 12px 24px; background: #007cba; color: white; text-decoration: none; border-radius: 5px; margin: 10px 5px; }
            .highlight { background: #f8f9fa; padding: 15px; border-left: 4px solid #007cba; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class="email-container">
            <div class="email-header">
                <h1>' . esc_html($site_name) . '</h1>
            </div>
            <div class="email-content">
                ' . $content . '
            </div>
            <div class="email-footer">
                <p>This email was sent by <a href="' . esc_url($site_url) . '">' . esc_html($site_name) . '</a></p>
                <p>If you have questions, reply to this email or contact us directly.</p>
            </div>
        </div>
    </body>
    </html>';
}

function cce_get_first_name_from_email($email) {
    $parts = explode('@', $email);
    $username = $parts[0];
    
    if (strpos($username, '.') !== false) {
        $name_parts = explode('.', $username);
        return ucfirst($name_parts[0]);
    }
    
    return ucfirst($username);
}

// Email preview functionality
add_action('admin_menu', function () {
    add_submenu_page(
        'cce_settings',
        'Email Preview',
        'Email Preview',
        'manage_options',
        'cce_email_preview',
        'cce_email_preview_page'
    );
});

function cce_email_preview_page() {
    $template_type = isset($_GET['template']) ? sanitize_text_field($_GET['template']) : 'welcome';
    
    ?>
    <div class="wrap">
        <h1>📧 Email Template Preview</h1>
        
        <p>
            <a href="?page=cce_email_preview&template=welcome" class="button <?php echo $template_type === 'welcome' ? 'button-primary' : ''; ?>">Welcome Email</a>
            <a href="?page=cce_email_preview&template=warning" class="button <?php echo $template_type === 'warning' ? 'button-primary' : ''; ?>">Warning Email</a>
            <a href="?page=cce_email_preview&template=unenroll" class="button <?php echo $template_type === 'unenroll' ? 'button-primary' : ''; ?>">Unenrollment Email</a>
        </p>
        
        <div style="border: 1px solid #ddd; padding: 20px; margin: 20px 0; background: white;">
            <?php
            $sample_placeholders = array(
                '{first_name}' => 'John',
                '{last_name}' => 'Doe',
                '{email}' => 'john.doe@example.com',
                '{course_name}' => 'Advanced Spanish Conversation',
                '{canvas_url}' => 'https://courses.lenguax.com/login/canvas',
                '{cohort_id}' => '12345',
                '{site_name}' => get_bloginfo('name'),
                '{support_email}' => get_option('cce_email_from_address', 'admin@lenguax.com'),
                '{expires_date}' => date('F j, Y', time() + (7 * 24 * 60 * 60)),
                '{days_remaining}' => '7'
            );
            
            switch ($template_type) {
                case 'welcome':
                    $subject_template = get_option('cce_welcome_email_subject', 'Welcome to {course_name}! 🎓');
                    $body_template = get_option('cce_welcome_email_template', '');
                    break;
                case 'warning':
                    $subject_template = get_option('cce_warning_email_subject', '⚠️ Your Course Access Expires Soon');
                    $body_template = get_option('cce_warning_email_template', '');
                    break;
                case 'unenroll':
                    $subject_template = get_option('cce_unenroll_email_subject', 'Course Access Removed - {course_name}');
                    $body_template = get_option('cce_unenroll_email_template', '');
                    break;
            }
            
            $preview_subject = str_replace(array_keys($sample_placeholders), array_values($sample_placeholders), $subject_template);
            $preview_body = str_replace(array_keys($sample_placeholders), array_values($sample_placeholders), $body_template);
            
            if (strpos($preview_body, '<') === false) {
                $preview_body = nl2br(esc_html($preview_body));
            }
            
            echo '<h3>Subject: ' . esc_html($preview_subject) . '</h3>';
            echo '<div style="border-top: 1px solid #eee; padding-top: 15px;">';
            echo cce_get_email_wrapper($preview_body);
            echo '</div>';
            ?>
        </div>
        
        <p>
            <a href="<?php echo admin_url('admin.php?page=cce_settings'); ?>" class="button">← Back to Settings</a>
        </p>
    </div>
    <?php
}

// ==============================================
// REFUND & CANCELLATION HANDLING SYSTEM
// ==============================================

// Hook into WooCommerce refund events
add_action('woocommerce_order_status_refunded', 'cce_handle_order_refund', 10, 1);
add_action('woocommerce_order_partially_refunded', 'cce_handle_partial_refund', 10, 2);

// Handle subscription cancellations (if using WooCommerce Subscriptions)
add_action('woocommerce_subscription_status_cancelled', 'cce_handle_subscription_cancel', 10, 1);
add_action('woocommerce_subscription_status_expired', 'cce_handle_subscription_expire', 10, 1);
add_action('woocommerce_subscription_status_on-hold', 'cce_handle_subscription_hold', 10, 1);

function cce_handle_order_refund($order_id) {
    if (!get_option('cce_enable_refund_handling', 1)) return;
    
    $order = wc_get_order($order_id);
    if (!$order) return;

    $email = $order->get_billing_email();
    $api_key = get_option('cce_canvas_api_key');
    $grace_period = get_option('cce_refund_grace_period', 0);
    
    foreach ($order->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        if (!$variation_id) continue;

        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        if (!$cohort_id) continue;

        $canvas_user_id = cce_get_canvas_user_id($email, $api_key);
        if ($canvas_user_id) {
            if ($grace_period > 0) {
                cce_schedule_delayed_unenrollment($canvas_user_id, $cohort_id, $email, 'Full Refund', $grace_period);
            } else {
                cce_unenroll_canvas_user($canvas_user_id, $cohort_id, $api_key, $email, 'Full Refund');
                cce_send_unenrollment_email($email, $cohort_id, 'Full Refund');
            }
        }
    }
}

function cce_handle_partial_refund($order_id, $refund_id) {
    if (!get_option('cce_enable_refund_handling', 1)) return;
    
    $refund = wc_get_order($refund_id);
    $order = wc_get_order($order_id);
    
    if (!$refund || !$order) return;

    $email = $order->get_billing_email();
    $api_key = get_option('cce_canvas_api_key');
    $grace_period = get_option('cce_refund_grace_period', 0);
    
    foreach ($refund->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        if (!$variation_id) continue;

        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        if (!$cohort_id) continue;

        $canvas_user_id = cce_get_canvas_user_id($email, $api_key);
        if ($canvas_user_id) {
            if ($grace_period > 0) {
                cce_schedule_delayed_unenrollment($canvas_user_id, $cohort_id, $email, 'Partial Refund', $grace_period);
            } else {
                cce_unenroll_canvas_user($canvas_user_id, $cohort_id, $api_key, $email, 'Partial Refund');
                cce_send_unenrollment_email($email, $cohort_id, 'Partial Refund');
            }
        }
    }
}

function cce_handle_subscription_cancel($subscription) {
    if (!get_option('cce_enable_refund_handling', 1)) return;
    
    $email = $subscription->get_billing_email();
    $api_key = get_option('cce_canvas_api_key');
    $grace_period = get_option('cce_subscription_grace_period', 7);
    
    foreach ($subscription->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        if (!$variation_id) continue;

        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        if (!$cohort_id) continue;

        $canvas_user_id = cce_get_canvas_user_id($email, $api_key);
        if ($canvas_user_id) {
            cce_schedule_delayed_unenrollment($canvas_user_id, $cohort_id, $email, 'Subscription Cancelled', $grace_period);
        }
    }
}

function cce_schedule_delayed_unenrollment($user_id, $cohort_id, $user_email, $reason, $days) {
    $scheduled_time = time() + ($days * 24 * 60 * 60);
    
    wp_schedule_single_event($scheduled_time, 'cce_delayed_unenrollment', array(
        'user_id' => $user_id,
        'cohort_id' => $cohort_id,
        'user_email' => $user_email,
        'reason' => $reason
    ));
    
    cce_log_enrollment($user_email, $user_id, $cohort_id, "⏰ Unenrollment scheduled for " . date('Y-m-d', $scheduled_time) . " ($reason)");
    cce_send_access_warning_email($user_email, $cohort_id, $days, $reason);
}

add_action('cce_delayed_unenrollment', 'cce_execute_delayed_unenrollment', 10, 1);

function cce_execute_delayed_unenrollment($args) {
    $api_key = get_option('cce_canvas_api_key');
    cce_unenroll_canvas_user($args['user_id'], $args['cohort_id'], $api_key, $args['user_email'], $args['reason'] . ' - Grace Period Expired');
    cce_send_unenrollment_email($args['user_email'], $args['cohort_id'], $args['reason']);
}

function cce_send_access_warning_email($email, $cohort_id, $days_remaining, $reason) {
    $first_name = cce_get_first_name_from_email($email);
    
    if (function_exists('cce_send_enhanced_enrollment_email')) {
        // Use enhanced email system if available
        return cce_send_enhanced_enrollment_email($email, $first_name, $cohort_id, null, 'warning');
    }
    
    // Fallback simple email
    $subject = "⚠️ Your Course Access Expires Soon";
    $grace_date = date('F j, Y', time() + ($days_remaining * 24 * 60 * 60));
    
    $message = "<h3>Important: Your Course Access is Ending</h3>";
    $message .= "<p>Due to a recent $reason, your access to the course (Cohort ID: $cohort_id) will end on <strong>$grace_date</strong>.</p>";
    $message .= "<p>You have <strong>$days_remaining days</strong> remaining to complete any coursework.</p>";
    $message .= '<p>If you believe this is an error, please contact <a href="mailto:admin@lenguax.com">admin@lenguax.com</a> immediately.</p>';
    
    wp_mail($email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
}

function cce_send_unenrollment_email($email, $cohort_id, $reason) {
    $first_name = cce_get_first_name_from_email($email);
    
    if (function_exists('cce_send_enhanced_enrollment_email')) {
        return cce_send_enhanced_enrollment_email($email, $first_name, $cohort_id, null, 'unenroll');
    }
    
    // Fallback simple email
    $subject = "Course Access Removed";
    $message = "<p>Your access to the course (Cohort ID: $cohort_id) has been removed.</p>";
    $message .= "<p>Reason: $reason</p>";
    $message .= '<p>If you have questions, contact <a href="mailto:admin@lenguax.com">admin@lenguax.com</a>.</p>';
    
    wp_mail($email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
}

// Add refund settings to admin
function cce_register_refund_settings() {
    register_setting('cce_settings_group', 'cce_refund_grace_period');
    register_setting('cce_settings_group', 'cce_subscription_grace_period');
    register_setting('cce_settings_group', 'cce_enable_refund_handling');
    
    add_settings_field(
        'cce_enable_refund_handling',
        'Enable Automatic Unenrollment',
        'cce_enable_refund_handling_callback',
        'cce_settings',
        'cce_api_settings'
    );
    
    add_settings_field(
        'cce_refund_grace_period',
        'Refund Grace Period (Days)',
        'cce_refund_grace_period_callback',
        'cce_settings',
        'cce_api_settings'
    );
    
    add_settings_field(
        'cce_subscription_grace_period',
        'Subscription Grace Period (Days)',
        'cce_subscription_grace_period_callback',
        'cce_settings',
        'cce_api_settings'
    );
}
add_action('admin_init', 'cce_register_refund_settings');

function cce_enable_refund_handling_callback() {
    $enabled = get_option('cce_enable_refund_handling', 1);
    echo '<label><input type="checkbox" name="cce_enable_refund_handling" value="1" ' . checked($enabled, 1, false) . '> Automatically unenroll users when orders are refunded or subscriptions cancelled</label>';
}

function cce_refund_grace_period_callback() {
    $days = get_option('cce_refund_grace_period', 0);
    echo '<input type="number" name="cce_refund_grace_period" value="' . esc_attr($days) . '" min="0" max="30" style="width: 60px;"> days';
    echo '<p class="description">How many days to wait before removing access after a refund (0 = immediate)</p>';
}

function cce_subscription_grace_period_callback() {
    $days = get_option('cce_subscription_grace_period', 7);
    echo '<input type="number" name="cce_subscription_grace_period" value="' . esc_attr($days) . '" min="0" max="90" style="width: 60px;"> days';
    echo '<p class="description">How many days to wait before removing access after subscription cancellation</p>';
}

// ==============================================
// CUSTOMER DASHBOARD & COURSE MANAGEMENT
// ==============================================

// Add Canvas Courses tab to WooCommerce My Account
add_filter('woocommerce_account_menu_items', 'cce_add_courses_tab', 40);

function cce_add_courses_tab($menu_items) {
    $new_menu_items = array();
    foreach ($menu_items as $key => $item) {
        $new_menu_items[$key] = $item;
        if ($key === 'orders') {
            $new_menu_items['canvas-courses'] = '🎓 My Courses';
        }
    }
    return $new_menu_items;
}

// Register the endpoint
add_action('init', 'cce_add_courses_endpoint');

function cce_add_courses_endpoint() {
    add_rewrite_endpoint('canvas-courses', EP_ROOT | EP_PAGES);
}

// Content for the courses tab
add_action('woocommerce_account_canvas-courses_endpoint', 'cce_courses_content');

function cce_courses_content() {
    $user = wp_get_current_user();
    $user_enrollments = cce_get_user_enrollments($user->user_email);
    
    ?>
    <div class="cce-courses-dashboard">
        <h3>🎓 My Canvas Courses</h3>
        
        <?php if (!empty($user_enrollments)): ?>
            <div class="cce-courses-grid">
                <?php foreach ($user_enrollments as $enrollment): ?>
                    <div class="cce-course-card">
                        <div class="cce-course-header">
                            <h4><?php echo esc_html($enrollment['course_name']); ?></h4>
                            <span class="cce-status cce-status-<?php echo esc_attr($enrollment['status_class']); ?>">
                                <?php echo esc_html($enrollment['status_text']); ?>
                            </span>
                        </div>
                        
                        <div class="cce-course-details">
                            <p><strong>Enrolled:</strong> <?php echo esc_html($enrollment['enrolled_date']); ?></p>
                            <?php if ($enrollment['expires_date']): ?>
                                <p><strong>Access Until:</strong> <?php echo esc_html($enrollment['expires_date']); ?></p>
                            <?php endif; ?>
                        </div>
                        
                        <div class="cce-course-actions">
                            <?php if ($enrollment['canvas_url']): ?>
                                <a href="<?php echo esc_url($enrollment['canvas_url']); ?>" 
                                   class="button cce-btn-primary" 
                                   target="_blank">
                                    🚀 Open Course
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="cce-no-courses">
                <p>📚 You're not enrolled in any courses yet.</p>
                <p><a href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>" class="button">Browse Courses</a></p>
            </div>
        <?php endif; ?>
        
        <div class="cce-help-section">
            <h4>Need Help?</h4>
            <ul>
                <li>📧 <a href="mailto:admin@lenguax.com">Contact Support</a></li>
                <li>🔗 <a href="https://courses.lenguax.com/login/canvas" target="_blank">Direct Canvas Login</a></li>
            </ul>
        </div>
    </div>
    
    <style>
        .cce-courses-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin: 20px 0;
        }
        
        .cce-course-card {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 20px;
            background: #fff;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        .cce-course-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            border-bottom: 1px solid #eee;
            padding-bottom: 10px;
        }
        
        .cce-course-header h4 {
            margin: 0;
            color: #333;
        }
        
        .cce-status {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
            text-transform: uppercase;
        }
        
        .cce-status-active { background: #d4edda; color: #155724; }
        .cce-status-completed { background: #d1ecf1; color: #0c5460; }
        .cce-status-suspended { background: #f8d7da; color: #721c24; }
        .cce-status-expired { background: #e2e3e5; color: #383d41; }
        
        .cce-course-details p {
            margin: 8px 0;
            color: #666;
        }
        
        .cce-course-actions {
            margin: 15px 0;
        }
        
        .cce-btn-primary {
            background: #007cba !important;
            color: white !important;
            border: none !important;
            padding: 8px 16px !important;
            border-radius: 4px !important;
            text-decoration: none !important;
        }
        
        .cce-no-courses {
            text-align: center;
            padding: 40px 20px;
            color: #666;
        }
        
        .cce-help-section {
            margin-top: 40px;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 8px;
        }
        
        .cce-help-section ul {
            list-style: none;
            padding: 0;
        }
        
        .cce-help-section li {
            margin: 8px 0;
        }
    </style>
    <?php
}

function cce_get_user_enrollments($user_email) {
    $enrollments = array();
    $logs = get_option('cce_enrollment_log', array());
    
    $user_logs = array_filter($logs, function($log) use ($user_email) {
        return $log['email'] === $user_email && 
               strpos($log['status'], '✅') !== false && 
               strpos($log['status'], 'Unenrolled') === false;
    });
    
    foreach ($user_logs as $log) {
        $course_data = cce_get_course_details_from_cohort($log['cohort_id']);
        
        $enrollment = array(
            'course_name' => $course_data['course_name'] ?: 'Course (ID: ' . $log['cohort_id'] . ')',
            'enrolled_date' => date('M j, Y', strtotime($log['date'])),
            'status_text' => 'Active',
            'status_class' => 'active',
            'canvas_url' => 'https://courses.lenguax.com/login/canvas',
            'expires_date' => null
        );
        
        $enrollments[] = $enrollment;
    }
    
    return $enrollments;
}

function cce_get_course_details_from_cohort($cohort_id) {
    $variations = get_posts(array(
        'post_type' => 'product_variation',
        'posts_per_page' => -1,
        'meta_query' => array(
            array(
                'key' => 'canvas_cohort_id',
                'value' => $cohort_id,
                'compare' => '='
            )
        )
    ));
    
    if (!empty($variations)) {
        $variation = $variations[0];
        $parent_id = wp_get_post_parent_id($variation->ID);
        $course_name = get_the_title($parent_id) . ' - ' . get_the_title($variation->ID);
        
        return array(
            'course_name' => $course_name,
            'product_id' => $parent_id,
            'variation_id' => $variation->ID
        );
    }
    
    return array(
        'course_name' => null,
        'product_id' => null,
        'variation_id' => null
    );
}

// Add enrollment info to order confirmation
add_action('woocommerce_order_details_after_order_table', 'cce_add_canvas_info_to_order');

function cce_add_canvas_info_to_order($order) {
    $canvas_enrollments = array();
    
    foreach ($order->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        if (!$variation_id) continue;
        
        $cohort_id = get_post_meta($variation_id, 'canvas_cohort_id', true);
        if ($cohort_id) {
            $canvas_enrollments[] = array(
                'name' => $item->get_name(),
                'cohort_id' => $cohort_id
            );
        }
    }
    
    if (!empty($canvas_enrollments)) {
        ?>
        <div class="cce-order-canvas-info" style="margin-top: 20px; padding: 15px; background: #f8f9fa; border-radius: 5px;">
            <h3>🎓 Your Course Access</h3>
            <p>You've been enrolled in the following courses:</p>
            <ul>
                <?php foreach ($canvas_enrollments as $enrollment): ?>
                    <li><strong><?php echo esc_html($enrollment['name']); ?></strong></li>
                <?php endforeach; ?>
            </ul>
            <p>
                <a href="https://courses.lenguax.com/login/canvas" target="_blank" class="button">
                    🚀 Access Your Courses
                </a>
                <a href="<?php echo esc_url(wc_get_account_endpoint_url('canvas-courses')); ?>" class="button button-secondary">
                    📋 My Courses Dashboard
                </a>
            </p>
            <p><small>Check your email for Canvas login instructions if this is your first time.</small></p>
        </div>
        <?php
    }
}

function cce_get_course_id_from_section($section_id, $api_key) {
    $url = "https://courses.lenguax.com/api/v1/sections/$section_id";
    $response = wp_remote_get($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key)
    ));

    if (is_wp_error($response)) return false;

    $body = json_decode(wp_remote_retrieve_body($response), true);
    return $body['course_id'] ?? false;
}

function cce_get_or_create_canvas_group($section_id, $api_key) {
    $course_id = cce_get_course_id_from_section($section_id, $api_key);
    if (!$course_id) return false;

    $category_name = 'Groups for Course ' . $course_id;
    $group_name = 'Group for Section ' . $section_id;

    $category_key = 'cce_canvas_group_category_id_' . $course_id;
    $category_id = get_option($category_key);

    if (!$category_id) {
        $url = "https://courses.lenguax.com/api/v1/courses/$course_id/group_categories";
        $response = wp_remote_post($url, array(
            'headers' => array('Authorization' => 'Bearer ' . $api_key),
            'body' => array('name' => $category_name)
        ));

        if (is_wp_error($response)) return false;
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!isset($body['id'])) return false;

        $category_id = $body['id'];
        update_option($category_key, $category_id);
    }

    // Check for existing group
    $url = "https://courses.lenguax.com/api/v1/group_categories/$category_id/groups";
    $response = wp_remote_get($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key)
    ));
    if (is_wp_error($response)) return false;

    $groups = json_decode(wp_remote_retrieve_body($response), true);
    foreach ($groups as $group) {
        if ($group['name'] === $group_name) {
            return $group['id'];
        }
    }

    // Create the group
    $url = "https://courses.lenguax.com/api/v1/group_categories/$category_id/groups";
    $response = wp_remote_post($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key),
        'body' => array('name' => $group_name)
    ));
    if (is_wp_error($response)) return false;

    $body = json_decode(wp_remote_retrieve_body($response), true);
    return $body['id'] ?? false;
}


function cce_add_user_to_canvas_group($user_id, $group_id, $api_key) {
    $url = "https://courses.lenguax.com/api/v1/groups/$group_id/memberships";
    $response = wp_remote_post($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key),
        'body' => array('user_id' => $user_id)
    ));
    return !is_wp_error($response);
}


// Shortcode for courses dashboard
add_shortcode('canvas_my_courses', 'cce_courses_shortcode');

function cce_courses_shortcode($atts) {
    if (!is_user_logged_in()) {
        return '<p>Please <a href="' . wp_login_url() . '">log in</a> to view your courses.</p>';
    }
    
    ob_start();
    cce_courses_content();
    return ob_get_clean();
} 
?>