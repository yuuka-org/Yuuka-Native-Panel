<?php
declare(strict_types=1);

/**
 * English translation of app/lang/id.php. Keep the KEY STRUCTURE
 * identical between every language file - PanelLocale::get() looks up
 * the same dotted path regardless of which file is active, and falls
 * back to this file for anything missing from a non-English locale (see
 * app/helpers/locale.php).
 */
return [
    'common' => [
        'save' => 'Save',
        'cancel' => 'Cancel',
        'delete' => 'Delete',
        'edit' => 'Edit',
        'back' => 'Back',
        'yes' => 'Yes',
        'no' => 'No',
        'active' => 'Active',
        'inactive' => 'Inactive',
        'enabled' => 'Enabled',
        'disabled' => 'Disabled',
        'status' => 'Status',
        'action' => 'Action',
        'domain' => 'Domain',
        'loading' => 'Loading...',
        'confirm' => 'Confirm',
        'close' => 'Close',
    ],
    'topbar' => [
        'settings' => 'Settings',
        'logout' => 'Logout',
        'toggle_theme' => 'Toggle dark/light mode',
        'toggle_sidebar' => 'Collapse/expand sidebar',
        'language' => 'Language',
        'menu' => 'Open menu',
        'role' => 'Role',
        'skip_to_content' => 'Skip to content',
    ],
    'sidebar' => [
        'dashboard' => 'Dashboard',
        'website' => 'Website',
        'app_installer' => 'App Installer',
        'wp_manager' => 'WP Manager',
        'file_manager' => 'File Manager',
        'database' => 'Database',
        'domain' => 'Domain',
        'nginx_config' => 'Nginx Config',
        'cron_jobs' => 'Cron Jobs',
        'log' => 'Log',
        'cloudflare_tunnel' => 'Cloudflare Tunnel',
        'system' => 'System',
        'security' => 'Firewall & Fail2ban',
        'terminal' => 'Terminal',
        'user_management' => 'User Management',
        'settings' => 'Settings',
        'plugin' => 'Plugin',
        'nav_label' => 'Main navigation',
        'group_sites' => 'Sites & Apps',
        'group_server' => 'Server',
        'group_panel' => 'Panel',
        'group_plugins' => 'Extensions',
    ],
    'login' => [
        'subtitle' => 'Sign in to manage your server',
        'username' => 'Username',
        'password' => 'Password',
        'submit' => 'Login',
        'error_required' => 'Username and password are required.',
        'remember' => 'Remember this device ({days} days)',
        '2fa_title' => 'Two-Step Verification',
        '2fa_hint' => 'Enter the 6-digit code from your authenticator app for {user}.',
        '2fa_code' => 'Authentication code',
        '2fa_backup_hint' => "Can't open the app? Enter one of your backup codes (format XXXXX-XXXXX).",
        '2fa_submit' => 'Verify',
        '2fa_cancel' => 'Cancel, back to login',
    ],
    'footer' => [
        'brand' => 'Yuuka Server Panel',
    ],
    'settings' => [
        'default_language' => 'Panel Default Language',
        'default_language_help' => 'Applies to every admin, unless that admin picks their own language via the topbar language switcher.',
    ],
];
