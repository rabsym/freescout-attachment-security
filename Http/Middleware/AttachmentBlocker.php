<?php

namespace Modules\AttachmentSecurity\Http\Middleware;

use Module;
use Modules\AttachmentSecurity\Services\ArchiveScanner;
use Modules\AttachmentSecurity\Logging\LoggerAttachmentSecurity;

/**
 * Attachment Blocker Middleware
 *
 * Handles attachment download blocking based on file extension and blocking mode.
 * Separated from ServiceProvider in v3.0.0 for better code organization.
 * v3.2.0: Added multi-format archive scanning (ZIP, RAR, TAR, GZ, BZ2).
 *
 * @package Modules\AttachmentSecurity
 * @author  Raimundo Alba
 * @version 3.7.0
 */
class AttachmentBlocker
{
    const MODE_ALL = 'all';
    const MODE_REGULAR = 'regular';
    const MODE_DISABLED = 'disabled';

    // Unreadable archive modes
    const UNREADABLE_MODE_BLOCK = 'block';
    const UNREADABLE_MODE_ALLOW = 'allow';

    /**
     * Inspect a successful attachment download response.
     *
     * v3.7.0: Called from the 'middleware.web.custom_handle.response' filter,
     * i.e. after FreeScout has validated the attachment id/token. The file
     * name is taken from the database record, never from the request URL,
     * so URL tricks (trailing whitespace, missing id) cannot bypass the checks.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Symfony\Component\HttpFoundation\Response  $response
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle($request, $response)
    {
        $blockingMode = Module::getOption('attachmentsecurity', 'blocking_mode', self::MODE_ALL);
        if ($blockingMode === self::MODE_DISABLED) {
            return $response;
        }

        $attachment = $this->resolveAttachment($request);
        if (!$attachment) {
            // Cannot happen after core validation, but never break the download
            return $response;
        }

        $extension = self::normalizeExtension($attachment->file_name);

        // Files without extension
        if ($extension === '') {
            $blockNoExtension = Module::getOption('attachmentsecurity', 'block_no_extension', config('attachmentsecurity.block_no_extension'));
            if ($blockNoExtension) {
                return $this->blockDownload($request, $response, $attachment, '', 'no_extension');
            }
            return $response;
        }

        // Get blocked extensions (with cache clear)
        \Cache::forget('module_options_attachmentsecurity');
        $blockedExtStr = Module::getOption('attachmentsecurity', 'blocked_extensions', config('attachmentsecurity.blocked_extensions'));
        $blockedExtensions = array_filter(array_map('trim', explode(',', strtolower($blockedExtStr))));

        // Check if extension is directly blocked
        if (in_array($extension, $blockedExtensions)) {
            return $this->blockDownload($request, $response, $attachment, $extension, 'regular');
        }

        // Check if this is an archive that should be scanned
        $archiveScanEnabled = Module::getOption('attachmentsecurity', 'archive_scan_enabled', false);

        // Get available archive formats from capabilities (not from archive_extensions setting)
        $archiveExtensions = [];
        if ($archiveScanEnabled) {
            $capabilitiesJson = Module::getOption('attachmentsecurity', 'archive_capabilities');
            if ($capabilitiesJson) {
                $capabilities = is_array($capabilitiesJson) ? $capabilitiesJson : json_decode($capabilitiesJson, true);
                if ($capabilities) {
                    foreach ($capabilities as $format => $info) {
                        if ($info['available'] ?? false) {
                            $archiveExtensions[] = $format;

                            // Add alternative extensions for compound formats
                            // TGZ requires both TAR and GZ
                            if ($format === 'gz' && isset($capabilities['tar']) && ($capabilities['tar']['available'] ?? false)) {
                                $archiveExtensions[] = 'tgz';  // .tgz is tar.gz
                            }
                            // TBZ2/TB2 require both TAR and BZ2
                            elseif ($format === 'bz2' && isset($capabilities['tar']) && ($capabilities['tar']['available'] ?? false)) {
                                $archiveExtensions[] = 'tbz2'; // .tbz2 is tar.bz2
                                $archiveExtensions[] = 'tb2';  // .tb2 is tar.bz2
                            }
                        }
                    }
                }
            }
        }

        if ($archiveScanEnabled && !empty($archiveExtensions) && in_array($extension, $archiveExtensions)) {
            return $this->handleArchiveScan($request, $response, $attachment, $extension, $blockedExtensions);
        }

        return $response;
    }

    /**
     * Resolve the attachment record exactly as FreeScout's OpenController does:
     * by id when present, otherwise by directory + file name.
     *
     * @param \Illuminate\Http\Request $request
     * @return \App\Attachment|null
     */
    protected function resolveAttachment($request)
    {
        $id = $request->query('id');
        if ($id) {
            return \App\Attachment::find($id);
        }

        $route = $request->route();
        if (!$route) {
            return null;
        }

        $fileDir = $route->parameter('dir_1') . DIRECTORY_SEPARATOR
                 . $route->parameter('dir_2') . DIRECTORY_SEPARATOR
                 . $route->parameter('dir_3') . DIRECTORY_SEPARATOR;

        return \App\Attachment::where('file_dir', $fileDir)
            ->where('file_name', $route->parameter('file_name'))
            ->first();
    }

    /**
     * Get a normalized, lower-case file extension.
     *
     * Trailing dots and whitespace are stripped first, because Windows removes
     * them when saving ("malware.exe." ends up as "malware.exe").
     *
     * @param string $filename
     * @return string
     */
    public static function normalizeExtension($filename): string
    {
        $name = rtrim(trim((string)$filename), ". \t\r\n\0\x0B");
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * Handle archive scanning for ZIP files (v3.1.0)
     * 
     * Configurable behavior: can block or allow unreadable archives based on settings
     *
     * @param \Illuminate\Http\Request $request
     * @param \Symfony\Component\HttpFoundation\Response $response
     * @param \App\Attachment $attachment
     * @param string $extension File extension
     * @param array $blockedExtensions List of blocked extensions
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function handleArchiveScan($request, $response, $attachment, $extension, $blockedExtensions)
    {
        try {
            // Get physical file path
            $filepath = storage_path('app/' . $attachment->getStorageFilePath());
            
            if (!file_exists($filepath)) {
                // File doesn't exist - fail-safe: allow download
                return $response;
            }

            // Scan the archive
            $maxNestingDepth = Module::getOption('attachmentsecurity', 'max_nesting_depth', config('attachmentsecurity.max_nesting_depth'));
            $scanner = new ArchiveScanner();
            try {
                $result = $scanner->scan($filepath, $blockedExtensions, max(0, min(2, (int)$maxNestingDepth)));
            } finally {
                // v3.7.0: always remove temp files, whatever path the scan took
                $scanner->cleanupTempPaths();
            }

            // Check if scanning resulted in an error
            if ($result['error']) {
                // Get unreadable archives mode
                $unreadableMode = Module::getOption('attachmentsecurity', 'unreadable_archives_mode', config('attachmentsecurity.unreadable_archives_mode'));
                
                if ($unreadableMode === self::UNREADABLE_MODE_BLOCK) {
                    // Block mode: block the unreadable archive
                    return $this->blockDownload($request, $response, $attachment, $extension, 'unreadable', $result);
                } else {
                    // Allow mode: log error and allow download (fail-safe)
                    $this->log('ARCHIVE SCAN FAILED', [
                        'file' => $attachment->file_name,
                        'error' => $result['error']
                    ]);
                    return $response;
                }
            }

            // Check if archive is blocked
            if ($result['blocked']) {
                if ($result['encrypted']) {
                    // Encrypted archive - block it
                    return $this->blockDownload($request, $response, $attachment, $extension, 'encrypted');
                } else {
                    // Contains blocked files - block it
                    return $this->blockDownload($request, $response, $attachment, $extension, 'archive', $result);
                }
            }

            // Archive is clean, allow download
            return $response;

        } catch (\Throwable $e) {
            // v3.7.0: unexpected scanner failures follow the unreadable archives setting
            $unreadableMode = Module::getOption('attachmentsecurity', 'unreadable_archives_mode', config('attachmentsecurity.unreadable_archives_mode'));

            if ($unreadableMode === self::UNREADABLE_MODE_BLOCK) {
                return $this->blockDownload($request, $response, $attachment, $extension, 'unreadable', [
                    'error' => 'Scanner exception: ' . $e->getMessage(),
                ]);
            }

            $this->log('ARCHIVE SCAN EXCEPTION', [
                'file' => $attachment->file_name,
                'exception' => $e->getMessage()
            ]);
            return $response;
        }
    }

    /**
     * Block a download and show blocked page
     *
     * @param \Illuminate\Http\Request $request
     * @param \Symfony\Component\HttpFoundation\Response $response Original download response
     * @param \App\Attachment $attachment
     * @param string $extension File extension
     * @param string $blockType Type: 'regular', 'encrypted', 'archive', 'unreadable', 'no_extension'
     * @param array|null $scanResult Scan result for archive/unreadable blocks
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function blockDownload($request, $response, $attachment, $extension, $blockType = 'regular', $scanResult = null)
    {

        // Decrypt and load the existing session from the cookie
        // (the guard auth() may not be initialized yet at middleware level)
        if (!session()->isStarted()) {
            try {
                $cookieValue = $request->cookies->get(config('session.cookie'));
                if ($cookieValue) {
                    $decryptedId = app('encrypter')->decrypt($cookieValue, false);
                    // Laravel cookie format: "hash|session_id"
                    if (str_contains($decryptedId, '|')) {
                        $decryptedId = explode('|', $decryptedId)[1];
                    }
                    session()->setId($decryptedId);
                }
            } catch (\Exception $e) {
                // If decryption fails, proceed with new session
            }
            session()->start();
        }

        // Check blocking mode (applies to all block types)
        $blockingMode = Module::getOption('attachmentsecurity', 'blocking_mode', self::MODE_ALL);
        
        if ($blockingMode === self::MODE_DISABLED) {
            return $response;
        }

        if ($blockingMode === self::MODE_REGULAR && auth()->check() && auth()->user()->isAdmin()) {
            // Admin bypass: deliver the original download
            return $response;
        }

        $filename = $attachment->file_name;

        $user = 'guest';
        try {
            $sessionKey = 'login_web_' . sha1(\Illuminate\Auth\SessionGuard::class);
            $sessionUserId = session()->get($sessionKey);
            if ($sessionUserId) {
                $userObj = \App\User::find($sessionUserId);
                if ($userObj) {
                    $user = $userObj->email;
                }
            }
        } catch (\Exception $e) {
            // Fallback a 'guest'
        }

        // Get ticket number from attachment
        $ticketNumber = 'unknown';
        try {
            if ($attachment->thread && $attachment->thread->conversation) {
                $ticketNumber = $attachment->thread->conversation->number;
            }
        } catch (\Exception $e) {
            // Ignore
        }

        // Determine message, log, and email reason based on block type
        $emailReason = '';
        
        if ($blockType === 'no_extension') {
            // File without extension block
            $customMessage = $this->resolveMessage('block_message', 'default.block_message');
            
            $this->log('FILE WITHOUT EXTENSION BLOCKED', [
                'user' => $user,
                'ticket' => $ticketNumber,
                'file' => $filename
            ]);

            $emailReason = __('email.reason_no_extension');
            
            $safeMessage = htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8');
            $message = str_replace(
                ['{filename}', '{extension}'],
                [
                    '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($filename) . '</span>',
                    '<span style="color: #000; font-weight: bold;">no extension</span>'
                ],
                $safeMessage
            );
            
        } elseif ($blockType === 'encrypted') {
            // Encrypted archive block
            $customMessage = $this->resolveMessage('encrypted_archive_block_message', 'default.encrypted_archive_block_message');
            
            $this->log('ENCRYPTED ARCHIVE BLOCKED', [
                'user' => $user,
                'ticket' => $ticketNumber,
                'file' => $filename
            ]);

            $emailReason = __('email.reason_encrypted');

            $safeMessage = htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8');
            $message = str_replace(
                '{filename}',
                '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($filename) . '</span>',
                $safeMessage
            );

        } elseif ($blockType === 'archive' && $scanResult) {
            // Archive with blocked content
            $customMessage = $this->resolveMessage('archive_block_message', 'default.archive_block_message');
            
            $blockedFileNames = array_map(function($file) {
                return $file['name'];
            }, $scanResult['files']);

            $this->log('ARCHIVE CONTAINS BLOCKED FILES', [
                'user' => $user,
                'ticket' => $ticketNumber,
                'archive' => $filename,
                'blocked_files' => $blockedFileNames,
                'nesting_level' => $scanResult['nesting_level']
            ]);

            $blockedFilesStr = implode(', ', $blockedFileNames);
            $emailReason = __('email.reason_archive') . ' ' . $blockedFilesStr;

            $safeMessage = htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8');
            
            $message = str_replace(
                ['{filename}', '{blocked_files}'],
                [
                    '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($filename) . '</span>',
                    '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($blockedFilesStr) . '</span>'
                ],
                $safeMessage
            );

        } elseif ($blockType === 'unreadable' && $scanResult) {
            // Unreadable archive block
            $customMessage = $this->resolveMessage('unreadable_archive_block_message', 'default.unreadable_archive_block_message');
            
            $errorMsg = $scanResult['error'] ?? 'Unknown error';
            
            $this->log('UNREADABLE ARCHIVE BLOCKED', [
                'user' => $user,
                'ticket' => $ticketNumber,
                'file' => $filename,
                'error' => $errorMsg
            ]);

            $emailReason = __('email.reason_unreadable');

            $safeMessage = htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8');
            $message = str_replace(
                '{filename}',
                '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($filename) . '</span>',
                $safeMessage
            );

        } else {
            // Regular extension block (v3.0.0 logic)
            $customMessage = $this->resolveMessage('block_message', 'default.block_message');
            
            $this->log('BLOCKING DOWNLOAD', [
                'user' => $user,
                'ticket' => $ticketNumber,
                'file' => $filename,
                'extension' => $extension
            ]);

            $emailReason = __('email.reason_extension') . ' .' . $extension;

            $safeMessage = htmlspecialchars($customMessage, ENT_QUOTES, 'UTF-8');
            $message = str_replace(
                ['{filename}', '{extension}'],
                [
                    '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($filename) . '</span>',
                    '<span style="color: #000; font-weight: bold;">' . htmlspecialchars($extension) . '</span>'
                ],
                $safeMessage
            );
        }

        // Send email notification
        $this->sendEmailNotification($user, $ticketNumber, $filename, $emailReason);

        // Get page customization
        $pageTitle = $this->resolveMessage('page_title', 'default.page_title');
        $backgroundColor = Module::getOption('attachmentsecurity', 'background_color', '#4A90E2, #5C6AC4');

        // Generate and send blocked page
        $html = $this->generateBlockedPageHTML($message, $pageTitle, $backgroundColor);
        
        return response($html, 403)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Disposition', 'inline; filename="download-blocked.html"')
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Generate blocked page HTML dynamically.
     */
    protected function generateBlockedPageHTML($message, $pageTitle = '🚫 Download Blocked', $backgroundColor = '#4A90E2, #5C6AC4')
    {
        $messageHtml = $message;
        $pageTitleHtml = htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');
        $closeLabel = __('Close');
        
        // Parse background colors
        // v3.7.0: only hex colors reach the CSS (also covers values stored by older versions)
        if (!\Modules\AttachmentSecurity\Providers\AttachmentSecurityServiceProvider::isValidBackgroundColor(trim((string)$backgroundColor))) {
            $backgroundColor = '#4A90E2, #5C6AC4';
        }
        $colors = array_map('trim', explode(',', $backgroundColor));
        $color1 = $colors[0] ?? '#4A90E2';
        $color2 = $colors[1] ?? $color1;
        
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Download Blocked</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            background: linear-gradient(135deg, {$color1} 0%, {$color2} 100%);
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            max-width: 600px;
            width: 100%;
            padding: 50px;
            text-align: center;
            animation: slideIn 0.5s ease-out;
        }
        @keyframes slideIn {
            from { opacity: 0; transform: translateY(-30px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .icon {
            width: 120px;
            height: 120px;
            margin: 0 auto 30px;
            background: linear-gradient(135deg, #E74C3C 0%, #C0392B 100%);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 10px 30px rgba(231, 76, 60, 0.3);
        }
        .icon svg { width: 60px; height: 60px; fill: white; }
        h1 { color: #2C3E50; font-size: 32px; margin-bottom: 20px; font-weight: 700; }
        .message { color: #7F8C8D; font-size: 18px; line-height: 1.6; margin-bottom: 35px; }
        button {
            padding: 15px 35px;
            font-size: 16px;
            font-weight: 600;
            border: none;
            border-radius: 10px;
            cursor: pointer;
            background: linear-gradient(135deg, {$color1} 0%, {$color2} 100%);
            color: white;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.4);
            transition: all 0.3s ease;
        }
        button:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(102, 126, 234, 0.6); }
    </style>
</head>
<body>
    <div class="container">
        <div class="icon">
            <svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                <path d="M12 2L3 7v5c0 5.55 3.84 10.74 9 12 5.16-1.26 9-6.45 9-12V7l-9-5zm0 10h7c-.53 4.12-3.28 7.79-7 8.94V12H5V7.89l7-3.78v8.89z"/>
            </svg>
        </div>
        <h1>{$pageTitleHtml}</h1>
        <div class="message">
            <p><strong>{$messageHtml}</strong></p>
        </div>
        <button onclick="handleClose()">✕ {$closeLabel}</button>
    </div>
    <script>
        function handleClose() {
            window.close();
            setTimeout(function() {
                window.history.back();
            }, 100);
        }
    </script>
</body>
</html>
HTML;
    }


    /**
     * Send email notification when a file is blocked
     * 
     * @param string $user User email
     * @param string $ticketNumber Ticket number
     * @param string $filename Blocked filename
     * @param string $reason Blocking reason
     */
    protected function sendEmailNotification($user, $ticketNumber, $filename, $reason)
    {
        try {
            // Check if notifications are enabled
            $emailEnabled = Module::getOption('attachmentsecurity', 'email_notifications_enabled', config('attachmentsecurity.email_notifications_enabled'));
            
            if (!$emailEnabled) {
                $this->log('EMAIL NOTIFICATION SKIPPED', [
                    'reason' => 'Email notifications are disabled'
                ]);
                return;
            }

            // Get notification email
            $notificationEmail = Module::getOption('attachmentsecurity', 'notification_email', config('attachmentsecurity.notification_email'));
            
            if (empty($notificationEmail) || !filter_var($notificationEmail, FILTER_VALIDATE_EMAIL)) {
                $this->log('EMAIL NOTIFICATION SKIPPED', [
                    'reason' => 'No valid email configured',
                    'configured_email' => $notificationEmail
                ]);
                return;
            }

            // Get email subject template
            $subjectTemplate = $this->resolveMessage('notification_subject', 'default.notification_subject');
            
            // Replace variables in subject
            $subject = str_replace(
                ['{user}', '{ticket}', '{filename}', '{reason}'],
                [$user, $ticketNumber, $filename, $reason],
                $subjectTemplate
            );

            // Build email body
            $body = $this->buildEmailBody($user, $ticketNumber, $filename, $reason);

            // CRITICAL: Force load SMTP configuration from FreeScout's database
            // Laravel defaults to sendmail, but FreeScout stores SMTP in options table
            $mailDriver = \Option::get('mail_driver', 'smtp');
            $mailHost = \Option::get('mail_host');
            $mailPort = \Option::get('mail_port', 587);
            $mailUsername = \Option::get('mail_username');
            $mailPassword = \Option::get('mail_password');
            $mailEncryption = \Option::get('mail_encryption', 'tls');
            $mailFromAddress = \Option::get('mail_from');
            $mailFromName = \Option::get('mail_from_name', 'FreeScout');
            
            // Decrypt password if encrypted (FreeScout stores passwords encrypted)
            if ($mailPassword && strpos($mailPassword, 'eyJ') === 0) {
                try {
                    $mailPassword = decrypt($mailPassword);
                } catch (\Exception $e) {
                    // Silent fail - password decryption failed
                    return;
                }
            }
            
            // Fallback: use username as FROM if FROM address is empty
            if (empty($mailFromAddress) && !empty($mailUsername)) {
                $mailFromAddress = $mailUsername;
            }
            
            // Set mail configuration from database
            config([
                'mail.driver' => $mailDriver,
                'mail.host' => $mailHost,
                'mail.port' => $mailPort,
                'mail.username' => $mailUsername,
                'mail.password' => $mailPassword,
                'mail.encryption' => $mailEncryption,
                'mail.from' => [
                    'address' => $mailFromAddress,
                    'name' => $mailFromName,
                ],
            ]);

            // Send email silently (no logging except PHP errors)
            try {
                \Mail::raw($body, function($message) use ($notificationEmail, $subject, $mailFromAddress, $mailFromName) {
                    $message->to($notificationEmail)
                           ->subject($subject);
                    
                    // Set FROM address (required by SMTP)
                    if ($mailFromAddress) {
                        $message->from($mailFromAddress, $mailFromName);
                    }
                });
            } catch (\Exception $e) {
                // Silent fail - email sending failed
            }

        } catch (\Exception $e) {
            // Silent fail - outer exception
        }
    }

    /**
     * Build email notification body
     * 
     * @param string $user User email
     * @param string $ticketNumber Ticket number
     * @param string $filename Blocked filename
     * @param string $reason Blocking reason
     * @return string
     */
    protected function buildEmailBody($user, $ticketNumber, $filename, $reason)
    {
        $timestamp     = date('Y-m-d H:i:s');
        $labelTitle    = __('email.incident_report_title');
        $labelIntro    = __('email.incident_report_intro');
        $labelDetails  = __('email.incident_details');
        $labelUser     = __('email.user');
        $labelTicket   = __('email.ticket');
        $labelFilename = __('email.filename');
        $labelReason   = __('email.reason');
        $labelDatetime = __('email.datetime');
        $labelFooter   = __('email.footer');

        return <<<EMAIL
{$labelTitle}
========================================

{$labelIntro}

{$labelDetails}
-----------------
{$labelUser}    {$user}
{$labelTicket}  #{$ticketNumber}
{$labelFilename}{$filename}
{$labelReason}  {$reason}
{$labelDatetime}{$timestamp}

========================================
{$labelFooter}
EMAIL;
    }

    /**
     * Resolve a stored message applying i18n when no value is in DB.
     *
     * If the database has a stored value it is returned as-is.
     * If no value is stored, the translation key is resolved via __().
     *
     * @param string $key       Option key
     * @param string $configKey Translation key used as default
     * @return string
     */
    protected function resolveMessage(string $key, string $configKey): string
    {
        $stored = Module::getOption('attachmentsecurity', $key);

        if (!empty($stored)) {
            return $stored;
        }

        return __($configKey);
    }

    /**
     * Log helper method using LoggerAttachmentSecurity
     * 
     * @param string $message Log message
     * @param array $context Additional context data
     */
    protected function log($message, $context = [])
    {
        // Sanitize context to ensure valid UTF-8 and remove problematic characters for log viewers
        if (!empty($context)) {
            array_walk_recursive($context, function(&$value) {
                if (is_string($value)) {
                    // Remove non-UTF-8 characters and ensure valid encoding
                    $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
                    // Remove control characters that could break log viewers
                    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x9F]/u', '', $value);
                    // Remove quotes to avoid JSON escaping issues in log viewers
                    $value = str_replace(['"', "'", '\\'], ['', '', ''], $value);
                    // Replace problematic keywords that break FreeScout log viewer
                    $value = str_ireplace('error:', 'error', $value);
                }
            });
        }

        $contextStr = !empty($context) ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
        $logEntry = "[MIDDLEWARE] {$message}{$contextStr}";

        LoggerAttachmentSecurity::alert($logEntry);

    }
}

