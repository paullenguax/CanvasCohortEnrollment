<?php
/*
Plugin Name: Canvas Cohort Enrollment (Fixed)
Plugin URI:  https://www.lenguax.com
Description: Connects WooCommerce purchases to Canvas LMS cohorts - FIXED VERSION
Version:     1.1
Author:      Your Name
License:     GPL2
*/

// Safety & Setup
if (!defined('ABSPATH')) exit;

define('CCE_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('CCE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('CCE_DEBUG', true); // Set to false in production

// Load text domain
add_action('init', function () {
    load_plugin_textdomain('canvas-cohort-enrollment', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// ==============================================
// DEBUG LOGGING FUNCTION
// ==============================================
function cce_log($message, $level = 'INFO') {
    if (CCE_DEBUG) {
        error_log('[CCE-' . $level . '] ' . $message);
    }
}

// ==============================================
// ADMIN SETTINGS PAGE (IMPROVED)
// ==============================================
function cce_add_admin_menu() {
    add_menu_page(
        'Canvas Cohort Enrollment',  
        'Canvas Enrollment',         
        'manage_options',            
        'cce_settings',              
        'cce_settings_page',         
        'dashicons-welcome-learn-more', 
        100                          
    );
}
add_action('admin_menu', 'cce_add_admin_menu');

function cce_settings_page() {
    $api_key = get_option('cce_canvas_api_key', '');
    $canvas_url = get_option('cce_canvas_url', 'https://courses.lenguax.com');
    $test_result = '';
    $account_info = '';

    if (!empty($api_key) && !empty($canvas_url)) {
        $test_data = cce_test_canvas_api($api_key, $canvas_url);
        $test_result = $test_data['message'];
        $account_info = $test_data['account_info'];
    }
    ?>
    <div class="wrap">
        <h1>Canvas Cohort Enrollment - Settings</h1>
        
        <?php if (!empty($account_info)): ?>
        <div class="notice notice-info">
            <p><strong>Canvas Account Info:</strong></p>
            <ul>
                <li><strong>Account ID:</strong> <?php echo esc_html($account_info['id'] ?? 'Unknown'); ?></li>
                <li><strong>Name:</strong> <?php echo esc_html($account_info['name'] ?? 'Unknown'); ?></li>
                <li><strong>Domain:</strong> <?php echo esc_html($account_info['domain'] ?? 'Unknown'); ?></li>
            </ul>
        </div>
        <?php endif; ?>
        
        <form method="post" action="options.php">
            <?php
            settings_fields('cce_settings_group');
            do_settings_sections('cce_settings');
            submit_button();
            ?>
        </form>

        <h2>Test API Connection</h2>
        <p><?php echo $test_result; ?></p>

        <?php if (!empty($api_key) && !empty($canvas_url)): ?>
        <div class="card" style="margin-top: 20px; max-width: 800px;">
            <h3>🔧 Advanced Testing</h3>
            <p>Use these tools to test specific functionality:</p>
            <p>
                <a href="<?php echo admin_url('admin.php?page=cce_settings&test_action=list_courses'); ?>" class="button">📚 List My Courses</a>
                <a href="<?php echo admin_url('admin.php?page=cce_settings&test_action=create_test_user'); ?>" class="button">👤 Test User Creation</a>
                <a href="<?php echo admin_url('admin.php?page=cce_settings&test_action=test_enrollment'); ?>" class="button">📝 Test Enrollment</a>
            </p>
            
            <?php
            if (isset($_GET['test_action'])) {
                echo '<div style="background: #f1f1f1; padding: 15px; margin: 15px 0; border-radius: 5px;">';
                echo '<h4>Test Results:</h4>';
                echo '<pre style="background: white; padding: 10px; overflow: auto; max-height: 400px;">';
                
                switch ($_GET['test_action']) {
                    case 'list_courses':
                        echo cce_test_list_courses($api_key, $canvas_url);
                        break;
                    case 'create_test_user':
                        echo cce_test_user_creation($api_key, $canvas_url);
                        break;
                    case 'test_enrollment':
                        echo cce_test_enrollment_process($api_key, $canvas_url);
                        break;
                }
                
                echo '</pre></div>';
            }
            ?>
        </div>
        <?php endif; ?>

        <div class="card" style="margin-top: 30px; max-width: 600px;">
            <h2>📊 Quick Actions</h2>
            <p style="margin-bottom: 15px;">Jump to commonly used features:</p>
            <p>
                <a href="<?php echo admin_url('admin.php?page=cce_enrollment_log'); ?>" class="button button-secondary">📋 View Enrollment Log</a>
                <a href="<?php echo admin_url('admin.php?page=cce_manual_enroll'); ?>" class="button button-secondary">👤 Manual Enroll User</a>
                <a href="<?php echo admin_url('admin.php?page=cce_data_cleanup'); ?>" class="button button-secondary">🧹 Data Cleanup</a>
            </p>
        </div>

        <?php cce_display_enrollment_summary(); ?>
    </div>
    <?php
}

function cce_register_settings() {
    register_setting('cce_settings_group', 'cce_canvas_api_key');
    register_setting('cce_settings_group', 'cce_canvas_url');
    register_setting('cce_settings_group', 'cce_canvas_account_id');
    register_setting('cce_settings_group', 'cce_admin_notifications');
    register_setting('cce_settings_group', 'cce_notification_email');
    
    // Email template settings
    register_setting('cce_settings_group', 'cce_email_from_name');
    register_setting('cce_settings_group', 'cce_email_from_address');
    register_setting('cce_settings_group', 'cce_welcome_email_subject');
    register_setting('cce_settings_group', 'cce_welcome_email_template');

    add_settings_section(
        'cce_api_settings',
        'Canvas API Configuration',
        'cce_api_settings_description',
        'cce_settings'
    );

    add_settings_field('cce_canvas_url', 'Canvas URL', 'cce_canvas_url_callback', 'cce_settings', 'cce_api_settings');
    add_settings_field('cce_canvas_api_key', 'Canvas API Key', 'cce_canvas_api_key_callback', 'cce_settings', 'cce_api_settings');
    add_settings_field('cce_canvas_account_id', 'Canvas Account ID', 'cce_canvas_account_id_callback', 'cce_settings', 'cce_api_settings');
    add_settings_field('cce_admin_notifications', 'Email Notifications', 'cce_admin_notifications_callback', 'cce_settings', 'cce_api_settings');
    add_settings_field('cce_notification_email', 'Notification Email', 'cce_notification_email_callback', 'cce_settings', 'cce_api_settings');
    
    // Email template section
    add_settings_section(
        'cce_email_settings',
        'Email Templates',
        'cce_email_settings_description',
        'cce_settings'
    );
    
    add_settings_field('cce_email_from_name', 'From Name', 'cce_email_from_name_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_email_from_address', 'From Email', 'cce_email_from_address_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_welcome_email_subject', 'Email Subject', 'cce_welcome_subject_callback', 'cce_settings', 'cce_email_settings');
    add_settings_field('cce_welcome_email_template', 'Email Template', 'cce_welcome_template_callback', 'cce_settings', 'cce_email_settings');
}
add_action('admin_init', 'cce_register_settings');

function cce_api_settings_description() {
    echo '<p>Configure your Canvas LMS connection. <strong>Make sure your API key has permissions to create users and manage enrollments.</strong></p>';
}

function cce_canvas_url_callback() {
    $url = get_option('cce_canvas_url', 'https://courses.lenguax.com');
    echo '<input type="url" name="cce_canvas_url" value="' . esc_attr($url) . '" size="50" placeholder="https://your-canvas.com" />';
    echo '<p class="description">Your Canvas URL without /api/v1 (e.g., https://canvas.instructure.com)</p>';
}

function cce_canvas_api_key_callback() {
    $api_key = get_option('cce_canvas_api_key', '');
    echo '<input type="text" name="cce_canvas_api_key" value="' . esc_attr($api_key) . '" size="70" />';
    echo '<p class="description">Generate this in Canvas: Account → Settings → Approved Integrations → New Access Token</p>';
}

function cce_canvas_account_id_callback() {
    $account_id = get_option('cce_canvas_account_id', '');
    echo '<input type="text" name="cce_canvas_account_id" value="' . esc_attr($account_id) . '" size="20" />';
    echo '<p class="description">Leave blank to auto-detect. Only fill if you know your specific account ID.</p>';
}

function cce_admin_notifications_callback() {
    $enabled = get_option('cce_admin_notifications', 1);
    echo '<label><input type="checkbox" name="cce_admin_notifications" value="1" ' . checked($enabled, 1, false) . '> Send email alerts for failed enrollments</label>';
}

function cce_notification_email_callback() {
    $email = get_option('cce_notification_email', get_option('admin_email'));
    echo '<input type="email" name="cce_notification_email" value="' . esc_attr($email) . '" size="30" />';
    echo '<p class="description">Where to send failure notifications</p>';
}

function cce_email_settings_description() {
    echo '<p>Customize the welcome email sent to students after enrollment. Use placeholders like {first_name}, {course_name}, {canvas_url}, etc.</p>';
    echo '<p><strong>Available Placeholders:</strong> {first_name}, {last_name}, {email}, {course_name}, {canvas_url}, {site_name}, {support_email}</p>';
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
    echo '<input type="text" name="cce_welcome_email_subject" value="' . esc_attr($value) . '" size="70" />';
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
    echo '<textarea name="cce_welcome_email_template" rows="20" cols="80" style="width: 100%; max-width: 600px;">' . esc_textarea($value) . '</textarea>';
    echo '<p class="description">HTML and plain text supported. Use {placeholders} for dynamic content.</p>';
}

// ==============================================
// IMPROVED API FUNCTIONS
// ==============================================
function cce_test_canvas_api($api_key, $canvas_url) {
    cce_log('Testing Canvas API connection');
    
    $url = rtrim($canvas_url, '/') . '/api/v1/accounts/self';
    
    $response = wp_remote_get($url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key
        ),
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        cce_log('API test failed: ' . $response->get_error_message(), 'ERROR');
        return array(
            'message' => '<span style="color: red;">❌ Connection Error: ' . $response->get_error_message() . '</span>',
            'account_info' => null
        );
    }
    
    $status_code = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    
    if ($status_code === 200) {
        $account_data = json_decode($body, true);
        
        // Auto-save account ID if not set
        if (empty(get_option('cce_canvas_account_id')) && isset($account_data['id'])) {
            update_option('cce_canvas_account_id', $account_data['id']);
        }
        
        cce_log('API test successful. Account: ' . ($account_data['name'] ?? 'Unknown'));
        
        return array(
            'message' => '<span style="color: green;">✅ API Key is valid! Connected to Canvas.</span>',
            'account_info' => $account_data
        );
    } else {
        cce_log('API test failed. Status: ' . $status_code . ' Body: ' . $body, 'ERROR');
        return array(
            'message' => '<span style="color: red;">❌ API Key invalid. Status: ' . $status_code . '</span>',
            'account_info' => null
        );
    }
}

function cce_get_canvas_account_id($api_key, $canvas_url) {
    $saved_account_id = get_option('cce_canvas_account_id');
    if (!empty($saved_account_id)) {
        return $saved_account_id;
    }
    
    // Auto-detect account ID
    $test_data = cce_test_canvas_api($api_key, $canvas_url);
    if ($test_data['account_info'] && isset($test_data['account_info']['id'])) {
        $account_id = $test_data['account_info']['id'];
        update_option('cce_canvas_account_id', $account_id);
        return $account_id;
    }
    
    return '1'; // Default fallback
}

function cce_get_canvas_user_id($email, $api_key, $canvas_url) {
    cce_log("Looking for Canvas user: $email");
    
    $url = rtrim($canvas_url, '/') . '/api/v1/accounts/self/users?search_term=' . urlencode($email);
    
    $response = wp_remote_get($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key),
        'timeout' => 30
    ));

    if (is_wp_error($response)) {
        cce_log('Error searching for user: ' . $response->get_error_message(), 'ERROR');
        return false;
    }

    $body = json_decode(wp_remote_retrieve_body($response), true);
    
    if (!empty($body) && isset($body[0]['id'])) {
        cce_log("Found existing Canvas user ID: " . $body[0]['id']);
        return $body[0]['id'];
    }
    
    cce_log("No existing Canvas user found for: $email");
    return false;
}

function cce_create_canvas_user($email, $first_name, $last_name, $api_key, $canvas_url) {
    cce_log("Creating Canvas user: $email");
    
    $account_id = cce_get_canvas_account_id($api_key, $canvas_url);
    $url = rtrim($canvas_url, '/') . "/api/v1/accounts/$account_id/users";
    
    $full_name = trim($first_name . ' ' . $last_name);
    $sortable_name = trim($last_name . ', ' . $first_name);
    
    $body = array(
        'user' => array(
            'name' => $full_name,
            'short_name' => $first_name,
            'sortable_name' => $sortable_name
        ),
        'pseudonym' => array(
            'unique_id' => $email,
            'send_confirmation' => true
        )
    );

    cce_log('Creating user with data: ' . json_encode($body));

    $response = wp_remote_post($url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 30
    ));

    if (is_wp_error($response)) {
        cce_log('Error creating user: ' . $response->get_error_message(), 'ERROR');
        return false;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $response_body = wp_remote_retrieve_body($response);
    
    cce_log("User creation response - Status: $status_code, Body: $response_body");

    if ($status_code === 200 || $status_code === 201) {
        $user_data = json_decode($response_body, true);
        if (isset($user_data['id'])) {
            cce_log("Successfully created Canvas user ID: " . $user_data['id']);
            return $user_data['id'];
        }
    }
    
    cce_log("Failed to create Canvas user. Status: $status_code", 'ERROR');
    return false;
}

function cce_enroll_canvas_user_in_section($user_id, $section_id, $api_key, $canvas_url, $user_email) {
    cce_log("Attempting to enroll user $user_id in section $section_id");
    
    // Step 1: Check if already enrolled
    $check_url = rtrim($canvas_url, '/') . "/api/v1/sections/$section_id/enrollments?user_id=$user_id";
    
    $check_response = wp_remote_get($check_url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key),
        'timeout' => 30
    ));

    if (!is_wp_error($check_response)) {
        $existing_enrollments = json_decode(wp_remote_retrieve_body($check_response), true);
        if (!empty($existing_enrollments)) {
            cce_log("User already enrolled in section");
            cce_log_enrollment($user_email, $user_id, $section_id, '👀 Already enrolled');
            return true;
        }
    }

    // Step 2: Proceed to enroll
    $enroll_url = rtrim($canvas_url, '/') . "/api/v1/sections/$section_id/enrollments";

    $body = array(
        'enrollment' => array(
            'user_id' => $user_id,
            'type' => 'StudentEnrollment',
            'enrollment_state' => 'active'
        )
    );

    cce_log('Enrollment request: ' . json_encode($body));

    $response = wp_remote_post($enroll_url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        ),
        'body' => json_encode($body),
        'timeout' => 30
    ));

    if (is_wp_error($response)) {
        cce_log('Enrollment API error: ' . $response->get_error_message(), 'ERROR');
        cce_log_enrollment_with_notification($user_email, $user_id, $section_id, '❌ Failed (API Error: ' . $response->get_error_message() . ')');
        return false;
    }

    $status_code = wp_remote_retrieve_response_code($response);
    $response_body = wp_remote_retrieve_body($response);
    
    cce_log("Enrollment response - Status: $status_code, Body: $response_body");

    if ($status_code === 200 || $status_code === 201) {
        cce_log("Successfully enrolled user in section");
        cce_log_enrollment_with_notification($user_email, $user_id, $section_id, '✅ Enrolled');
        return true;
    } else {
        cce_log("Enrollment failed with status $status_code", 'ERROR');
        cce_log_enrollment_with_notification($user_email, $user_id, $section_id, '❌ Failed - HTTP ' . $status_code . ': ' . $response_body);
        return false;
    }
}

// ==============================================
// MAIN ENROLLMENT PROCESSING
// ==============================================
add_action('woocommerce_order_status_completed', 'cce_process_order_enrollment', 10, 1);



// ==============================================
// LOGGING AND NOTIFICATIONS
// ==============================================
function cce_log_enrollment($user_email, $canvas_user_id, $cohort_id, $status) {
    $logs = get_option('cce_enrollment_log', array());
    $logs[] = array(
        'date' => current_time('mysql'),
        'email' => $user_email,
        'canvas_user_id' => $canvas_user_id,
        'cohort_id' => $cohort_id,
        'status' => $status
    );
    
    // Keep only last 1000 entries
    if (count($logs) > 1000) {
        $logs = array_slice($logs, -1000);
    }
    
    update_option('cce_enrollment_log', $logs);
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
    $message .= "<p><strong>Section ID:</strong> $cohort_id</p>";
    $message .= "<p><strong>Status:</strong> $status</p>";
    $message .= "<p><strong>Time:</strong> " . current_time('mysql') . "</p>";
    $message .= "<hr>";
    $message .= "<p><a href='" . admin_url('admin.php?page=cce_enrollment_log') . "'>View Enrollment Log</a></p>";
    $message .= "<p><a href='" . admin_url('admin.php?page=cce_manual_enroll') . "'>Manual Enrollment</a></p>";
    
    wp_mail($admin_email, $subject, $message, array('Content-Type: text/html; charset=UTF-8'));
}

// ==============================================
// TESTING FUNCTIONS
// ==============================================
function cce_test_list_courses($api_key, $canvas_url) {
    $url = rtrim($canvas_url, '/') . '/api/v1/courses';
    $response = wp_remote_get($url, array(
        'headers' => array('Authorization' => 'Bearer ' . $api_key),
        'timeout' => 30
    ));
    
    if (is_wp_error($response)) {
        return 'Error: ' . $response->get_error_message();
    }
    
    $status = wp_remote_retrieve_response_code($response);
    $body = wp_remote_retrieve_body($response);
    
    return "Status: $status\nResponse: " . print_r(json_decode($body, true), true);
}

function cce_test_user_creation($api_key, $canvas_url) {
    $test_email = 'test+' . time() . '@example.com';
    $result = cce_create_canvas_user($test_email, 'Test', 'User', $api_key, $canvas_url);
    
    if ($result) {
        return "✅ Test user created successfully!\nUser ID: $result\nEmail: $test_email";
    } else {
        return "❌ Test user creation failed. Check debug logs.";
    }
}

function cce_test_enrollment_process($api_key, $canvas_url) {
    // This would need a real section ID to test
    return "ℹ️ To test enrollment, you need:\n1. A valid Section ID\n2. A test user\n3. Proper permissions\n\nUse the Manual Enrollment page for real testing.";
}

// ==============================================
// EMAIL FUNCTIONS (Enhanced)
// ==============================================
function cce_send_enrollment_email($email, $first_name, $section_id, $variation_id = null) {
    cce_log("Sending enrollment email to: $email");
    
    // Get custom email settings
    $from_name = get_option('cce_email_from_name', get_bloginfo('name'));
    $from_email = get_option('cce_email_from_address', 'admin@lenguax.com');
    $subject_template = get_option('cce_welcome_email_subject', 'Welcome to {course_name}! 🎓');
    $body_template = get_option('cce_welcome_email_template', '');
    
    // Get course info
    $course_info = cce_get_course_info_for_email($section_id, $variation_id);
    
    // Build placeholders
    $placeholders = array(
        '{first_name}' => $first_name,
        '{last_name}' => cce_get_last_name_from_email($email),
        '{email}' => $email,
        '{course_name}' => $course_info['course_name'],
        '{canvas_url}' => $course_info['canvas_url'],
        '{site_name}' => get_bloginfo('name'),
        '{support_email}' => $from_email
    );
    
    // Replace placeholders in subject and body
    $subject = str_replace(array_keys($placeholders), array_values($placeholders), $subject_template);
    $message = str_replace(array_keys($placeholders), array_values($placeholders), $body_template);
    
    // Convert plain text to HTML if needed
    if (strpos($message, '<') === false) {
        $message = nl2br(esc_html($message));
    }
    
    // Wrap in HTML template
    $message = cce_get_email_wrapper($message);
    
    // Set custom from headers
    add_filter('wp_mail_from', function() use ($from_email) { return $from_email; });
    add_filter('wp_mail_from_name', function() use ($from_name) { return $from_name; });
    
    $headers = array('Content-Type: text/html; charset=UTF-8');
    $result = wp_mail($email, $subject, $message, $headers);
    
    // Remove filters
    remove_all_filters('wp_mail_from');
    remove_all_filters('wp_mail_from_name');
    
    if ($result) {
        cce_log("Welcome email sent successfully to: $email");
    } else {
        cce_log("Failed to send welcome email to: $email", 'ERROR');
    }
    
    return $result;
}

function cce_get_course_info_for_email($section_id, $variation_id = null) {
    $course_name = 'Your Course';
    $canvas_url = get_option('cce_canvas_url', 'https://courses.lenguax.com') . '/login/canvas';
    
    if ($variation_id) {
        $parent_id = wp_get_post_parent_id($variation_id);
        $parent_title = get_the_title($parent_id);
        $variation_title = get_the_title($variation_id);
        
        if ($parent_title && $parent_title !== 'Auto Draft') {
            $course_name = $parent_title;
            if ($variation_title && $variation_title !== 'Auto Draft') {
                $course_name .= ' - ' . $variation_title;
            }
        }
    } else {
        // Try to find the course from section ID
        $variations = get_posts(array(
            'post_type' => 'product_variation',
            'meta_query' => array(
                array(
                    'key' => 'canvas_cohort_id',
                    'value' => $section_id,
                    'compare' => '='
                )
            )
        ));
        
        if (!empty($variations)) {
            $variation = $variations[0];
            $parent_id = wp_get_post_parent_id($variation->ID);
            $parent_title = get_the_title($parent_id);
            $variation_title = get_the_title($variation->ID);
            
            if ($parent_title && $parent_title !== 'Auto Draft') {
                $course_name = $parent_title;
                if ($variation_title && $variation_title !== 'Auto Draft') {
                    $course_name .= ' - ' . $variation_title;
                }
            }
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
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; margin: 0; padding: 0; }
            .email-container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .email-header { text-align: center; border-bottom: 2px solid #007cba; padding-bottom: 20px; margin-bottom: 20px; }
            .email-content { padding: 20px 0; }
            .email-footer { text-align: center; border-top: 1px solid #ddd; padding-top: 20px; margin-top: 20px; font-size: 12px; color: #666; }
            .button { display: inline-block; padding: 12px 24px; background: #007cba; color: white !important; text-decoration: none; border-radius: 5px; margin: 10px 5px; }
            .highlight { background: #f8f9fa; padding: 15px; border-left: 4px solid #007cba; margin: 15px 0; }
            a { color: #007cba; }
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

// ==============================================
// SUMMARY DISPLAY
// ==============================================
function cce_display_enrollment_summary() {
    $logs = get_option('cce_enrollment_log', array());
    if (empty($logs)) return;
    
    $total = count($logs);
    $successful = count(array_filter($logs, function($log) {
        return strpos($log['status'], '✅') !== false;
    }));
    $failed = count(array_filter($logs, function($log) {
        return strpos($log['status'], '❌') !== false;
    }));
    ?>
    <div class="card" style="margin-top: 20px; max-width: 600px;">
        <h2>📈 Enrollment Summary</h2>
        <div style="display: flex; gap: 20px; margin-top: 10px;">
            <div style="text-align: center; padding: 10px; background: #f0f0f1; border-radius: 4px;">
                <strong style="font-size: 18px;"><?php echo $total; ?></strong><br>
                <small>Total Enrollments</small>
            </div>
            <div style="text-align: center; padding: 10px; background: #d1eddb; border-radius: 4px;">
                <strong style="font-size: 18px; color: green;"><?php echo $successful; ?></strong><br>
                <small>Successful</small>
            </div>
            <div style="text-align: center; padding: 10px; background: #f8d7da; border-radius: 4px;">
                <strong style="font-size: 18px; color: red;"><?php echo $failed; ?></strong><br>
                <small>Failed</small>
            </div>
        </div>
    </div>
    <?php
}

// ==============================================
// ACTIVATION/DEACTIVATION HOOKS
// ==============================================
function cce_activate() {
    add_option('cce_canvas_api_key', '');
    add_option('cce_canvas_url', 'https://courses.lenguax.com');
    add_option('cce_canvas_account_id', '');
    add_option('cce_admin_notifications', 1);
    add_option('cce_notification_email', get_option('admin_email'));
    add_option('cce_enrollment_log', array());
    
    // Email template defaults
    add_option('cce_email_from_name', get_bloginfo('name'));
    add_option('cce_email_from_address', 'admin@lenguax.com');
    add_option('cce_welcome_email_subject', 'Welcome to {course_name}! 🎓');
    
    $default_template = 'Hi {first_name},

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
    
    add_option('cce_welcome_email_template', $default_template);
}
register_activation_hook(__FILE__, 'cce_activate');

function cce_deactivate() {
    // Don't delete options on deactivation - only on uninstall
    cce_log('Plugin deactivated');
}
register_deactivation_hook(__FILE__, 'cce_deactivate');

// ==============================================
// ADMIN MENU PAGES
// ==============================================

// Enrollment Log Page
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
    $logs = get_option('cce_enrollment_log', array());

    // Handle CSV export
    if (isset($_GET['cce_export_log']) && current_user_can('manage_options')) {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="canvas-enrollment-log-' . date('Y-m-d') . '.csv"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Date', 'User Email', 'Canvas User ID', 'Section ID', 'Status']);

        foreach ($logs as $log) {
            fputcsv($output, [
                $log['date'],
                $log['email'],
                $log['canvas_user_id'],
                $log['cohort_id'],
                strip_tags($log['status'])
            ]);
        }

        fclose($output);
        exit;
    }

    // Handle log clearing
    if (isset($_GET['cce_clear_log']) && $_GET['cce_clear_log'] === '1' && current_user_can('manage_options')) {
        delete_option('cce_enrollment_log');
        echo '<div class="notice notice-success is-dismissible"><p>🗑️ All enrollment logs cleared successfully!</p></div>';
        $logs = array();
    }

    echo '<div class="wrap"><h1>Canvas Enrollment Log</h1>';
    
    echo '<p style="margin-bottom: 20px;">';
    echo '<a href="' . esc_url(admin_url('admin.php?page=cce_enrollment_log&cce_export_log=1')) . '" class="button button-secondary">📥 Download CSV</a> ';
    echo '<a href="' . esc_url(admin_url('admin.php?page=cce_enrollment_log&cce_clear_log=1')) . '" class="button button-secondary" onclick="return confirm(\'Are you sure you want to clear all logs?\')">🗑️ Clear All Logs</a>';
    echo '</p>';
    
    // Filter buttons
    echo '<div style="background: #f1f1f1; padding: 10px; margin-bottom: 15px; border-radius: 4px;">';
    echo '<strong>Quick Filters:</strong> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log') . '" class="button button-small">All</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=success') . '" class="button button-small">✅ Success Only</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=failed') . '" class="button button-small">❌ Failed Only</a> ';
    echo '<a href="' . admin_url('admin.php?page=cce_enrollment_log&filter=today') . '" class="button button-small">📅 Today</a>';
    echo '</div>';

    // Apply filters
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

    // Display table
    echo '<table class="widefat striped"><thead><tr>';
    echo '<th>Date</th><th>User Email</th><th>Canvas User ID</th><th>Section ID</th><th>Status</th><th>Actions</th>';
    echo '</tr></thead><tbody>';

    if (!empty($filtered_logs)) {
        foreach (array_reverse($filtered_logs) as $log) {
            echo '<tr>';
            echo '<td>' . esc_html(date('M j, Y g:i A', strtotime($log['date']))) . '</td>';
            echo '<td>' . esc_html($log['email']) . '</td>';
            echo '<td>' . esc_html($log['canvas_user_id']) . '</td>';
            echo '<td>' . esc_html($log['cohort_id']) . '</td>';
            echo '<td>' . wp_kses_post($log['status']) . '</td>';
            echo '<td>';
            
            // Resend email button
            $resend_url = add_query_arg(array(
                'page' => 'cce_enrollment_log',
                'cce_resend_email' => 'true',
                'email' => urlencode($log['email']),
                'cohort' => urlencode($log['cohort_id']),
                'canvas_user_id' => urlencode($log['canvas_user_id']),
                'first_name' => urlencode(explode('@', $log['email'])[0])
            ), admin_url('admin.php'));
            
            echo '<a href="' . esc_url($resend_url) . '" class="button button-small">📧 Resend Email</a>';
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

// Handle email resending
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

// Manual Enrollment Page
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

function cce_render_manual_enroll_page() {
    ?>
    <div class="wrap">
        <h1>Manually Enroll a User in Canvas</h1>
        
        <?php
        // Handle form submission
        if (isset($_POST['cce_email'], $_POST['cce_first_name'], $_POST['cce_last_name'], $_POST['cce_variation_id'])) {
            $email = sanitize_email($_POST['cce_email']);
            $first_name = sanitize_text_field($_POST['cce_first_name']);
            $last_name = sanitize_text_field($_POST['cce_last_name']);
            $variation_id = absint($_POST['cce_variation_id']);
            $send_email = isset($_POST['cce_send_email']);

            $section_id = get_post_meta($variation_id, 'canvas_cohort_id', true);

            if (!$variation_id || !$section_id) {
                echo '<div class="notice notice-error"><p>❌ Invalid course selection or missing Canvas section ID.</p></div>';
            } else {
                $api_key = get_option('cce_canvas_api_key');
                $canvas_url = get_option('cce_canvas_url');

                if (empty($api_key) || empty($canvas_url)) {
                    echo '<div class="notice notice-error"><p>❌ Canvas API not configured. Please check settings.</p></div>';
                } else {
                    // Process enrollment
                    $canvas_user_id = cce_get_canvas_user_id($email, $api_key, $canvas_url);

                    if (!$canvas_user_id) {
                        $canvas_user_id = cce_create_canvas_user($email, $first_name, $last_name, $api_key, $canvas_url);
                    }

                    if ($canvas_user_id) {
                        $enrolled = cce_enroll_canvas_user_in_section($canvas_user_id, $section_id, $api_key, $canvas_url, $email);
                        
                        if ($enrolled) {
                            if ($send_email) {
                                cce_send_enrollment_email($email, $first_name, $section_id, $variation_id);
                            }
                            echo '<div class="notice notice-success is-dismissible"><p>✅ User ' . esc_html($email) . ' enrolled successfully!</p></div>';
                        } else {
                            echo '<div class="notice notice-error"><p>❌ Enrollment failed. Check the log for details.</p></div>';
                        }
                    } else {
                        echo '<div class="notice notice-error"><p>❌ Failed to create or find user in Canvas.</p></div>';
                    }
                }
            }
        }
        ?>
        
        <form method="post">
            <table class="form-table">
                <tr>
                    <th><label for="cce_email">Email *</label></th>
                    <td><input name="cce_email" type="email" required size="40"></td>
                </tr>
                <tr>
                    <th><label for="cce_first_name">First Name *</label></th>
                    <td><input name="cce_first_name" type="text" required size="30"></td>
                </tr>
                <tr>
                    <th><label for="cce_last_name">Last Name *</label></th>
                    <td><input name="cce_last_name" type="text" required size="30"></td>
                </tr>
                <tr>
                    <th><label for="cce_variation_id">Select Course *</label></th>
                    <td>
                        <select name="cce_variation_id" required style="width: 400px;">
                            <option value="">Select a course…</option>
                            <?php
                           // Get both simple products and variations with Canvas Section IDs
$products = get_posts(array(
    'post_type' => array('product', 'product_variation'),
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
foreach ($products as $product) {
    $section_id = get_post_meta($product->ID, 'canvas_cohort_id', true);
    
    if ($product->post_type === 'product') {
        // Simple product
        $product_title = get_the_title($product->ID);
        $grouped['Simple Products'][] = [
            'id' => $product->ID,
            'label' => "$product_title (Section ID: $section_id)"
        ];
    } else {
        // Product variation
        $parent_id = wp_get_post_parent_id($product->ID);
        $parent_title = get_the_title($parent_id);
        $variation_title = get_the_title($product->ID);
        $grouped[$parent_title][] = [
            'id' => $product->ID,
            'label' => "$variation_title (Section ID: $section_id)"
        ];
    }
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
                        <p class="description">Only courses with Canvas Section IDs are shown.</p>
                    </td>
                </tr>
                <tr>
                    <th>Send Welcome Email?</th>
                    <td><label><input type="checkbox" name="cce_send_email" value="1" checked> Yes, send welcome email</label></td>
                </tr>
            </table>
            <?php submit_button('Enroll User'); ?>
        </form>
        
        <div class="card" style="max-width: 600px; margin-top: 30px;">
            <h3>💡 Tips for Manual Enrollment</h3>
            <ul>
                <li>Make sure the Canvas Section ID is correct in your product variations</li>
                <li>Test with your own email first</li>
                <li>Check the enrollment log after each attempt</li>
                <li>Users will receive Canvas account setup emails if they're new</li>
            </ul>
        </div>
    </div>
    <?php
}

// Data Cleanup Page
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
    
    // Handle cleanup actions
    if (isset($_POST['cce_cleanup_action']) && current_user_can('manage_options')) {
        $action = sanitize_text_field($_POST['cce_cleanup_action']);
        
        switch ($action) {
            case 'clear_logs':
                delete_option('cce_enrollment_log');
                echo '<div class="notice notice-success is-dismissible"><p>✅ All enrollment logs cleared!</p></div>';
                $logs = array();
                $log_count = 0;
                break;
                
            case 'clear_test_logs':
                if (isset($_POST['confirm_test_cleanup'])) {
                    $test_patterns = ['test', 'demo', 'example', 'temp', 'fake', 'dummy'];
                    
                    $cleaned_logs = array_filter($logs, function($log) use ($test_patterns) {
                        $email = strtolower($log['email']);
                        foreach ($test_patterns as $pattern) {
                            if (strpos($email, $pattern) !== false) {
                                return false;
                            }
                        }
                        return true;
                    });
                    
                    $removed_count = count($logs) - count($cleaned_logs);
                    update_option('cce_enrollment_log', array_values($cleaned_logs));
                    
                    echo '<div class="notice notice-success is-dismissible"><p>✅ Removed ' . $removed_count . ' test log entries!</p></div>';
                    $logs = $cleaned_logs;
                    $log_count = count($logs);
                }
                break;
                
            case 'reset_settings':
                if (isset($_POST['confirm_reset'])) {
                    delete_option('cce_canvas_api_key');
                    delete_option('cce_canvas_url');
                    delete_option('cce_canvas_account_id');
                    delete_option('cce_admin_notifications');
                    delete_option('cce_notification_email');
                    
                    echo '<div class="notice notice-success is-dismissible"><p>✅ All plugin settings reset!</p></div>';
                }
                break;
        }
    }
    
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
                        Clear logs containing test emails (test, demo, example, temp, fake, dummy)
                    </label><br>
                    <button type="submit" class="button button-secondary" style="margin-top: 10px;">
                        🧪 Clear Test Data Only
                    </button>
                </form>
            <?php else: ?>
                <p><em>No logs to clean up.</em></p>
            <?php endif; ?>
        </div>
        
        <div class="card" style="max-width: 600px; margin-top: 20px;">
            <h2>Plugin Settings</h2>
            <p>Reset all plugin configuration to defaults.</p>
            
            <form method="post" style="margin-bottom: 15px;">
                <input type="hidden" name="cce_cleanup_action" value="reset_settings">
                <label>
                    <input type="checkbox" name="confirm_reset" required>
                    Reset all plugin settings (API key, Canvas URL, notifications)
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

// ==============================================
// WOOCOMMERCE PRODUCT FIELDS
// ==============================================

// Add Canvas Section ID field to simple products
add_action('woocommerce_product_options_general_product_data', function () {
    global $post;

    echo '<div class="options_group">';
    woocommerce_wp_text_input(array(
        'id' => 'canvas_cohort_id',
        'label' => 'Canvas Section ID',
        'desc_tip' => true,
        'description' => 'Enter the Canvas Section ID for this product. Find this in Canvas under Courses > [Your Course] > Sections.',
        'value' => get_post_meta($post->ID, 'canvas_cohort_id', true),
        'placeholder' => 'e.g., 12345'
    ));
    echo '</div>';
});

// Save simple product Canvas Section ID
add_action('woocommerce_process_product_meta', function ($post_id) {
    if (isset($_POST['canvas_cohort_id'])) {
        update_post_meta($post_id, 'canvas_cohort_id', sanitize_text_field($_POST['canvas_cohort_id']));
    }
});

// Add Canvas Section ID field to product variations
add_action('woocommerce_variation_options_pricing', function ($loop, $variation_data, $variation) {
    echo '<div class="options_group form-row form-row-full">';
    woocommerce_wp_text_input(array(
        'id' => 'canvas_cohort_id_' . $variation->ID,
        'label' => 'Canvas Section ID',
        'desc_tip' => true,
        'description' => 'Enter the Canvas Section ID for this variation. Each variation can have its own section.',
        'value' => get_post_meta($variation->ID, 'canvas_cohort_id', true),
        'placeholder' => 'e.g., 12345'
    ));
    echo '</div>';
}, 10, 3);

// Save variation Canvas Section ID
add_action('woocommerce_save_product_variation', function ($variation_id, $i) {
    if (isset($_POST['canvas_cohort_id_' . $variation_id])) {
        update_post_meta($variation_id, 'canvas_cohort_id', sanitize_text_field($_POST['canvas_cohort_id_' . $variation_id]));
    }
}, 10, 2);

// ==============================================
// DASHBOARD WIDGET
// ==============================================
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
    $recent_logs = array_slice(array_reverse($logs), 0, 5);
    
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
        echo '<ul style="margin: 0; max-height: 150px; overflow-y: auto;">';
        foreach ($recent_logs as $log) {
            $time = date('M j, g:i A', strtotime($log['date']));
            echo '<li style="margin-bottom: 5px; font-size: 12px;">';
            echo '<strong>' . wp_kses_post($log['status']) . '</strong> ';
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



// ==============================================
// MULTIPLE ENROLLEES FUNCTIONALITY
// ==============================================

// Add custom fields to checkout for additional enrollees
add_action('woocommerce_after_checkout_billing_form', 'cce_add_additional_enrollees_fields');

function cce_add_additional_enrollees_fields($checkout) {
    // Only show if cart contains Canvas courses
    if (!cce_cart_has_canvas_courses()) {
        return;
    }
    
    // Count total seats purchased
    $total_seats = 0;
    $course_names = array();
    foreach (WC()->cart->get_cart() as $cart_item) {
        $target_id = $cart_item['variation_id'] ?: $cart_item['product_id'];
        $section_id = get_post_meta($target_id, 'canvas_cohort_id', true);
        
        if ($section_id) {
            $total_seats += $cart_item['quantity'];
            $course_names[] = $cart_item['data']->get_name();
        }
    }
    
    if ($total_seats <= 1) {
        return; // Don't show additional enrollee fields if only 1 seat purchased
    }
    
    $max_additional = min(3, $total_seats - 1); // Max 3 additional, or seats minus purchaser
    $course_list = implode(', ', array_unique($course_names));
    
    echo '<div id="additional_enrollees_fields">';
    echo '<h3>👥 Additional Course Enrollees</h3>';
    echo '<div style="background: #e7f3ff; padding: 15px; border-radius: 5px; margin-bottom: 20px;">';
    echo "<p><strong>You've purchased {$total_seats} seat(s) for:</strong> {$course_list}</p>";
    echo "<p><strong>1 seat</strong> is for you (the purchaser). Please specify who should receive the remaining " . ($total_seats - 1) . " seat(s) below:</p>";
    echo '</div>';
    
    // Allow up to the number of additional seats purchased, max 3 for UI simplicity
    for ($i = 1; $i <= $max_additional; $i++) {
        $seat_num = $i + 1; // Since purchaser is seat 1
        echo '<div class="additional-enrollee" style="border: 1px solid #ddd; padding: 15px; margin: 10px 0; background: #f9f9f9;">';
        echo "<h4>Seat #{$seat_num} - Additional Enrollee</h4>";
        
        woocommerce_form_field("additional_enrollee_{$i}_first_name", array(
            'type' => 'text',
            'class' => array('form-row-first'),
            'label' => 'First Name',
            'placeholder' => 'Enter first name',
        ), $checkout->get_value("additional_enrollee_{$i}_first_name"));
        
        woocommerce_form_field("additional_enrollee_{$i}_last_name", array(
            'type' => 'text',
            'class' => array('form-row-last'),
            'label' => 'Last Name',
            'placeholder' => 'Enter last name',
        ), $checkout->get_value("additional_enrollee_{$i}_last_name"));
        
        woocommerce_form_field("additional_enrollee_{$i}_email", array(
            'type' => 'email',
            'class' => array('form-row-wide'),
            'label' => 'Email Address',
            'placeholder' => 'Enter email address',
            'required' => ($total_seats > 1), // Make required if multiple seats purchased
        ), $checkout->get_value("additional_enrollee_{$i}_email"));
        
        echo '</div>';
    }
    
    if ($total_seats > 4) {
        echo '<div style="background: #fff3cd; padding: 10px; border-radius: 5px; margin-top: 15px;">';
        echo "<p><strong>Large Team Order:</strong> You've purchased {$total_seats} seats but can only specify 3 additional enrollees here. ";
        echo "After your purchase, contact us at <strong>" . get_option('cce_notification_email', get_option('admin_email')) . "</strong> ";
        echo "with the remaining enrollee details and we'll complete the setup manually.</p>";
        echo '</div>';
    }
    
    echo '<p style="font-size: 0.9em; color: #666; margin-top: 15px;">';
    echo '💡 <strong>Note:</strong> Each enrollee will receive their own Canvas login credentials and welcome email. ';
    echo 'All enrollees will be enrolled in the same course sections as specified by your purchase.';
    echo '</p>';
    
    echo '</div>';
    
    // Enhanced JavaScript
    ?>
    <script type="text/javascript">
    jQuery(function($) {
        // Make additional enrollee fields required if multiple seats purchased
        function updateFieldRequirements() {
            var totalSeats = <?php echo $total_seats; ?>;
            var maxAdditional = <?php echo $max_additional; ?>;
            
            if (totalSeats > 1) {
                // Make first (totalSeats - 1) additional enrollee forms required
                var requiredForms = Math.min(maxAdditional, totalSeats - 1);
                
                for (var i = 1; i <= requiredForms; i++) {
                    $('#additional_enrollee_' + i + '_first_name').prop('required', true);
                    $('#additional_enrollee_' + i + '_last_name').prop('required', true);
                    $('#additional_enrollee_' + i + '_email').prop('required', true);
                    
                    // Add visual indicator
                    $('.additional-enrollee:nth-child(' + (i + 1) + ') h4').append(' <span style="color: red;">*</span>');
                }
            }
        }
        
        updateFieldRequirements();
        
        // Re-check when checkout updates
        $('body').on('updated_checkout', function() {
            updateFieldRequirements();
        });
    });
    </script>
    <?php
}

// Check if cart contains any Canvas courses
function cce_cart_has_canvas_courses() {
    if (!WC()->cart) return false;
    
    foreach (WC()->cart->get_cart() as $cart_item) {
        $product_id = $cart_item['product_id'];
        $variation_id = isset($cart_item['variation_id']) ? $cart_item['variation_id'] : 0;
        
        $target_id = $variation_id ?: $product_id;
        $section_id = get_post_meta($target_id, 'canvas_cohort_id', true);
        
        if ($section_id) {
            return true;
        }
    }
    
    return false;
}

// Validate additional enrollee fields
add_action('woocommerce_checkout_process', 'cce_validate_additional_enrollees');

function cce_validate_additional_enrollees() {
    for ($i = 1; $i <= 3; $i++) {
        $first_name = $_POST["additional_enrollee_{$i}_first_name"] ?? '';
        $last_name = $_POST["additional_enrollee_{$i}_last_name"] ?? '';
        $email = $_POST["additional_enrollee_{$i}_email"] ?? '';
        
        // If any field is filled, all fields are required for that enrollee
        if ($first_name || $last_name || $email) {
            if (empty($first_name)) {
                wc_add_notice("Additional Enrollee #$i: First name is required.", 'error');
            }
            if (empty($last_name)) {
                wc_add_notice("Additional Enrollee #$i: Last name is required.", 'error');
            }
            if (empty($email) || !is_email($email)) {
                wc_add_notice("Additional Enrollee #$i: Valid email address is required.", 'error');
            }
        }
    }
}

// Save additional enrollee data to order meta
add_action('woocommerce_checkout_update_order_meta', 'cce_save_additional_enrollees_to_order');

function cce_save_additional_enrollees_to_order($order_id) {
    $additional_enrollees = array();
    
    for ($i = 1; $i <= 3; $i++) {
        $first_name = $_POST["additional_enrollee_{$i}_first_name"] ?? '';
        $last_name = $_POST["additional_enrollee_{$i}_last_name"] ?? '';
        $email = $_POST["additional_enrollee_{$i}_email"] ?? '';
        
        if ($first_name && $last_name && $email) {
            $additional_enrollees[] = array(
                'first_name' => sanitize_text_field($first_name),
                'last_name' => sanitize_text_field($last_name),
                'email' => sanitize_email($email)
            );
        }
    }
    
    if (!empty($additional_enrollees)) {
        update_post_meta($order_id, '_cce_additional_enrollees', $additional_enrollees);
    }
}

// Display additional enrollees in admin order details
add_action('woocommerce_admin_order_data_after_billing_address', 'cce_display_additional_enrollees_in_admin');

function cce_display_additional_enrollees_in_admin($order) {
    $additional_enrollees = get_post_meta($order->get_id(), '_cce_additional_enrollees', true);
    
    if (!empty($additional_enrollees)) {
        echo '<div class="address">';
        echo '<p><strong>Additional Course Enrollees:</strong></p>';
        foreach ($additional_enrollees as $index => $enrollee) {
            $num = $index + 1;
            echo "<p><strong>Enrollee #$num:</strong><br>";
            echo esc_html($enrollee['first_name'] . ' ' . $enrollee['last_name']) . '<br>';
            echo '<a href="mailto:' . esc_attr($enrollee['email']) . '">' . esc_html($enrollee['email']) . '</a>';
            echo '</p>';
        }
        echo '</div>';
    }
}

// REPLACE the existing cce_process_order_enrollment function with this enhanced version
function cce_process_order_enrollment($order_id) {
    cce_log("Processing order enrollment for order: $order_id");
    
    $order = wc_get_order($order_id);
    if (!$order) {
        cce_log("Order not found: $order_id", 'ERROR');
        return;
    }

    $api_key = get_option('cce_canvas_api_key');
    $canvas_url = get_option('cce_canvas_url');
    
    if (empty($api_key) || empty($canvas_url)) {
        cce_log('Canvas API not configured', 'ERROR');
        return;
    }

    // Get primary customer (order purchaser)
    $primary_customer = array(
        'email' => $order->get_billing_email(),
        'first_name' => $order->get_billing_first_name(),
        'last_name' => $order->get_billing_last_name()
    );
    
    // Get additional enrollees
    $additional_enrollees = get_post_meta($order_id, '_cce_additional_enrollees', true) ?: array();
    
    // Combine all enrollees (primary + additional)
    $all_enrollees = array($primary_customer);
    $all_enrollees = array_merge($all_enrollees, $additional_enrollees);
    
    cce_log("Total enrollees for order $order_id: " . count($all_enrollees));

    // Process each product/variation
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        $variation_id = $item->get_variation_id();

        $target_id = $variation_id ?: $product_id;
        $section_id = get_post_meta($target_id, 'canvas_cohort_id', true);
        
        if (!$section_id) {
            cce_log("No Canvas section ID found for product/variation: $target_id");
            continue;
        }

        cce_log("Found Canvas section ID: $section_id for product: $target_id");

        // Enroll each person in this course
        foreach ($all_enrollees as $index => $enrollee) {
            $is_primary = ($index === 0);
            $person_type = $is_primary ? 'Primary' : 'Additional';
            
            cce_log("Processing $person_type enrollee: " . $enrollee['email']);

            // Get or create Canvas user
            $canvas_user_id = cce_get_canvas_user_id($enrollee['email'], $api_key, $canvas_url);
            if (!$canvas_user_id) {
                $canvas_user_id = cce_create_canvas_user($enrollee['email'], $enrollee['first_name'], $enrollee['last_name'], $api_key, $canvas_url);
            }

            if ($canvas_user_id) {
                // Enroll user in section
                $enrolled = cce_enroll_canvas_user_in_section($canvas_user_id, $section_id, $api_key, $canvas_url, $enrollee['email']);
                
                if ($enrolled) {
                    // Send welcome email
                    cce_send_enrollment_email($enrollee['email'], $enrollee['first_name'], $section_id, $variation_id);
                    
                    // Log with additional context
                    $log_status = $is_primary ? "✅ Enrolled (Primary Purchaser)" : "✅ Enrolled (Additional - paid by {$primary_customer['email']})";
                    cce_log_enrollment($enrollee['email'], $canvas_user_id, $section_id, $log_status);
                    
                    cce_log("Enrollment completed successfully for: " . $enrollee['email']);
                } else {
                    cce_log("Enrollment failed for: " . $enrollee['email'], 'ERROR');
                }
            } else {
                cce_log("Could not create/find Canvas user for: " . $enrollee['email'], 'ERROR');
                cce_log_enrollment_with_notification($enrollee['email'], 'N/A', $section_id, '❌ Failed to create Canvas user');
            }
        }
    }
}

// Add notice to order confirmation showing all enrollees
add_action('woocommerce_order_details_after_order_table', 'cce_add_enrollees_info_to_order_confirmation');

function cce_add_enrollees_info_to_order_confirmation($order) {
    $additional_enrollees = get_post_meta($order->get_id(), '_cce_additional_enrollees', true);
    
    // Check if order has Canvas courses
    $has_canvas_courses = false;
    foreach ($order->get_items() as $item) {
        $variation_id = $item->get_variation_id();
        $product_id = $item->get_product_id();
        $target_id = $variation_id ?: $product_id;
        
        if (get_post_meta($target_id, 'canvas_cohort_id', true)) {
            $has_canvas_courses = true;
            break;
        }
    }
    
    if (!$has_canvas_courses) {
        return;
    }
    
    echo '<div class="cce-order-enrollees-info" style="margin-top: 20px; padding: 15px; background: #f8f9fa; border-radius: 5px;">';
    echo '<h3>Course Enrollments</h3>';
    
    // Show primary enrollee
    echo '<p><strong>Primary Enrollee:</strong> ' . esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) . ' (' . esc_html($order->get_billing_email()) . ')</p>';
    
    // Show additional enrollees if any
    if (!empty($additional_enrollees)) {
        echo '<p><strong>Additional Enrollees:</strong></p>';
        echo '<ul>';
        foreach ($additional_enrollees as $enrollee) {
            echo '<li>' . esc_html($enrollee['first_name'] . ' ' . $enrollee['last_name']) . ' (' . esc_html($enrollee['email']) . ')</li>';
        }
        echo '</ul>';
    }
    
    echo '<p><em>All enrollees will receive welcome emails with Canvas login instructions.</em></p>';
    echo '</div>';
}

?>