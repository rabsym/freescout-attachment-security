<?php

/**
 * Attachment Security Module Configuration
 *
 * This configuration file defines default settings for the AttachmentSecurity module.
 * These values are used as fallbacks when no custom configuration exists in the database.
 *
 * @package Modules\AttachmentSecurity
 * @author  Raimundo Alba
 * @version 3.7.0
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Blocked File Extensions
    |--------------------------------------------------------------------------
    |
    | Default list of file extensions that will be blocked from downloads.
    |
    */
    'blocked_extensions' => 'exe,php,bat,cmd,htm,html,js,vbs,ps1,sh,phar',

    /*
    |--------------------------------------------------------------------------
    | Block Files Without Extension
    |--------------------------------------------------------------------------
    |
    | Block files that have no file extension (e.g., readme, makefile).
    | Applies to both direct attachments and files inside archives.
    |
    */
    'block_no_extension' => false,

    /*
    |--------------------------------------------------------------------------
    | Blocking Mode
    |--------------------------------------------------------------------------
    |
    | Who should be affected by the blocking rules.
    | Options: 'all', 'regular', 'disabled'
    |
    */
    'blocking_mode' => 'all',

    /*
    |--------------------------------------------------------------------------
    | Page Title
    |--------------------------------------------------------------------------
    |
    | Title shown on the blocked page.
    |
    */
    'page_title' => 'default.page_title',

    /*
    |--------------------------------------------------------------------------
    | Background Color
    |--------------------------------------------------------------------------
    |
    | Gradient background colors (comma-separated hex codes).
    |
    */
    'background_color' => '#4A90E2, #5C6AC4',

    /*
    |--------------------------------------------------------------------------
    | Block Messages
    |--------------------------------------------------------------------------
    |
    | Messages shown when downloads are blocked.
    | Available variables: {filename}, {extension}, {blocked_files}
    |
    */
    'block_message' => 'default.block_message',

    'archive_block_message' => 'default.archive_block_message',

    'encrypted_archive_block_message' => 'default.encrypted_archive_block_message',

    'unreadable_archive_block_message' => 'default.unreadable_archive_block_message',

    /*
    |--------------------------------------------------------------------------
    | Archive Scanning Settings
    |--------------------------------------------------------------------------
    |
    | Configuration for scanning compressed files.
    |
    */
    'archive_scan_enabled' => false,

    'archive_extensions' => 'zip',

    'max_nesting_depth' => 1,

    'unreadable_archives_mode' => 'block',

    /*
    |--------------------------------------------------------------------------
    | Archive Scan Resource Limits (v3.7.0)
    |--------------------------------------------------------------------------
    |
    | Limits for a single scan, shared by all nesting levels. They apply to
    | what the scanner actually extracts to disk (nested archives and the
    | content of .gz/.bz2 files), not to entries that are only listed.
    | When a limit is exceeded the archive is treated as unreadable, so it
    | follows the 'unreadable_archives_mode' setting. Use 0 for no limit.
    |
    */
    'scan_max_entries'    => 50000,
    'scan_max_total_size' => 1024 * 1024 * 1024,  // 1 GB extracted in total
    'scan_max_file_size'  => 500 * 1024 * 1024,   // 500 MB per extracted file

    /*
    |--------------------------------------------------------------------------
    | Email Notifications
    |--------------------------------------------------------------------------
    |
    | Send email alerts when files are blocked.
    | Uses FreeScout's existing SMTP configuration.
    |
    */
    'email_notifications_enabled' => false,

    'notification_email' => '',

    'notification_subject' => 'default.notification_subject',

];
