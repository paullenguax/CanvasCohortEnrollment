<?php
// Prevent direct file access
if (!defined('ABSPATH')) {
    exit;
}

// Add the settings page to the WordPress admin menu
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

// Render the settings page
function cce_settings_page() {
    $api_key = get_option('cce_canvas_api_key', '');
    $test_result = '';

    if (!empty($api_key)) {
        $test_result = cce_test_canvas_api($api_key);
    }
    ?>
    <div class="wrap">
        <h1>Canvas Cohort Enrollment - Settings</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('cce_settings_group');
            do_settings_sections('cce_settings');
            submit_button();
            ?>
        </form>

        <h2>Test API Connection</h2>
        <p><?php echo $test_result; ?></p>

        <div class="card" style="margin-top: 30px; max-width: 600px;">
            <h2>📊 Quick Actions</h2>
            <p style="margin-bottom: 15px;">Jump to commonly used features:</p>
            <p>
                <a href="<?php echo admin_url('admin.php?page=cce_enrollment_log'); ?>" class="button button-secondary">📋 View Enrollment Log</a>
                <a href="<?php echo admin_url('admin.php?page=cce_manual_enroll'); ?>" class="button button-secondary">👤 Manual Enroll User</a>
                <a href="<?php echo admin_url('admin.php?page=cce_data_cleanup'); ?>" class="button button-secondary">🧹 Data Cleanup</a>
            </p>
        </div>

        <?php
        $logs = get_option('cce_enrollment_log', array());
        if (!empty($logs)) {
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
        ?>
    </div>
    <?php
}

// Register settings
function cce_register_settings() {
    register_setting('cce_settings_group', 'cce_canvas_api_key');

    add_settings_section(
        'cce_api_settings',
        'Canvas API Configuration',
        null,
        'cce_settings'
    );

    add_settings_field(
        'cce_canvas_api_key',
        'Canvas API Key',
        'cce_canvas_api_key_callback',
        'cce_settings',
        'cce_api_settings'
    );
}
add_action('admin_init', 'cce_register_settings');

// Input field for API key
function cce_canvas_api_key_callback() {
    $api_key = get_option('cce_canvas_api_key', '');
    echo '<input type="text" name="cce_canvas_api_key" value="' . esc_attr($api_key) . '" size="50" />';
}

// Function to test API connection
function cce_test_canvas_api($api_key) {
    $canvas_url = 'https://courses.lenguax.com/api/v1/accounts'; 
    $response = wp_remote_get($canvas_url, array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key
        )
    ));
    if (is_wp_error($response)) {
        return '<span style="color: red;">Error: ' . $response->get_error_message() . '</span>';
    }
    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code === 200) {
        return '<span style="color: green;">✅ API Key is valid! Connected to Canvas.</span>';
    } else {
        return '<span style="color: red;">❌ API Key is invalid or Canvas is unreachable.</span>';
    }
}


