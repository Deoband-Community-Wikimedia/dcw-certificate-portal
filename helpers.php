<?php
/**
 * Shared helper functions for the DCW Certificate Portal
 */

require_once __DIR__ . '/helpers/otp.php';
require_once __DIR__ . '/helpers/invitation.php';
require_once __DIR__ . '/helpers/organization.php';
require_once __DIR__ . '/helpers/org_footer.php';
require_once __DIR__ . '/helpers/revocation.php';
require_once __DIR__ . '/helpers/hub_profile.php';
require_once __DIR__ . '/helpers/certificate_pdf.php';

if (!function_exists('event_categories')) {
    /**
     * Canonical list of event categories/types (issue #59).
     * Used to populate dropdowns and to validate submitted values.
     *
     * @return string[]
     */
    function event_categories() {
        return [
            'Conference',
            'Workshop',
            'Photography Competition',
            'Editathon',
            'Internship',
            'Learning Course',
            'Testing Event',
            'Other',
        ];
    }
}

if (!function_exists('event_category_label')) {
    /**
     * Returns the localized label for a given event category (issue #59).
     * If a translation key (e.g. 'category.workshop') exists, it returns
     * the translated string; otherwise returns the original category name.
     *
     * @param string $category
     * @return string
     */
    function event_category_label($category) {
        if (empty($category)) {
            return '';
        }
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $category), '-'));
        $key = 'category.' . $slug;
        $translated = __($key);
        return ($translated !== $key) ? $translated : $category;
    }
}

if (!function_exists('sanitizeForFilename')) {
    /**
     * Sanitizes a string to be safe for use as a filename.
     * Removes invalid filesystem characters (/ \ : * ? " < > |) and control characters.
     *
     * @param string $str
     * @return string
     */
    function sanitizeForFilename($str) {
        // Remove characters that are illegal in Windows/Linux/macOS filenames
        $str = preg_replace('/[\/\\\:\*\?"<>\|]/', '', $str);
        // Remove control characters (ASCII 0-31)
        $str = preg_replace('/[\x00-\x1F\x7F]/', '', $str);
        // Trim whitespace and dots
        $str = trim($str, " .");
        return $str === '' ? 'Untitled' : $str;
    }
}

if (!function_exists('getUniqueFilename')) {
    /**
     * Generates a unique filename in the target directory by appending numbers if collisions exist.
     *
     * @param string $dir Target directory with trailing slash
     * @param string $filename Original file name
     * @return string
     */
    function getUniqueFilename($dir, $filename) {
        $filename = preg_replace('/[^a-zA-Z0-9_\.-]/', '_', $filename);
        $info = pathinfo($filename);
        $name = $info['filename'];
        $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';
        
        $counter = 1;
        $newFilename = $filename;
        while (file_exists($dir . $newFilename)) {
            $newFilename = $name . '(' . $counter . ')' . $ext;
            $counter++;
        }
        return $newFilename;
    }
}

if (!function_exists('syncEventTemplateFolder')) {
    /**
     * Synchronizes and renames template folders on disk and updates template_file paths in database.
     *
     * @param PDO $pdo
     * @param int $eventId
     * @param string|null $oldEventName Previous event name if renamed in current request
     * @return array Summary of actions performed
     */
    function syncEventTemplateFolder($pdo, $eventId, $oldEventName = null) {
        $summary = [
            'event_id' => $eventId,
            'folders_renamed' => 0,
            'files_moved' => 0,
            'roles_updated' => 0,
            'directories_removed' => 0
        ];

        // Fetch current event info
        $stmt = $pdo->prepare("SELECT id, name FROM events WHERE id = ?");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch();
        if (!$event) {
            return $summary;
        }

        $expectedFolderName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $event['name']);
        $tplBaseDir = rtrim(__DIR__ . '/uploads/templates', '/\\') . '/';
        $expectedDir = $tplBaseDir . $expectedFolderName . '/';

        // 1. If oldEventName is explicitly provided and differs from expected
        if (!empty($oldEventName)) {
            $oldFolderName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $oldEventName);
            if ($oldFolderName !== $expectedFolderName) {
                $oldDir = $tplBaseDir . $oldFolderName . '/';
                if (is_dir($oldDir)) {
                    if (!is_dir($expectedDir)) {
                        // Direct rename of entire directory
                        if (@rename(rtrim($oldDir, '/\\'), rtrim($expectedDir, '/\\'))) {
                            $summary['folders_renamed']++;
                        }
                    } else {
                        // Target already exists, move files over
                        $items = @scandir($oldDir) ?: [];
                        foreach ($items as $item) {
                            if ($item === '.' || $item === '..') continue;
                            $src = $oldDir . $item;
                            if (is_file($src)) {
                                $destFilename = file_exists($expectedDir . $item) ? getUniqueFilename($expectedDir, $item) : $item;
                                if (@rename($src, $expectedDir . $destFilename)) {
                                    $summary['files_moved']++;
                                    // Update DB if filename changed
                                    if ($destFilename !== $item) {
                                        $stmtUpd = $pdo->prepare("UPDATE event_roles SET template_file = ? WHERE event_id = ? AND template_file = ?");
                                        $stmtUpd->execute([$expectedFolderName . '/' . $destFilename, $eventId, $oldFolderName . '/' . $item]);
                                    }
                                }
                            }
                        }
                        $remaining = array_diff(@scandir($oldDir) ?: [], ['.', '..']);
                        if (empty($remaining)) {
                            if (@rmdir($oldDir)) {
                                $summary['directories_removed']++;
                            }
                        }
                    }
                }

                // Update database references for oldFolderName
                $stmtRolesOld = $pdo->prepare("SELECT id, template_file FROM event_roles WHERE event_id = ?");
                $stmtRolesOld->execute([$eventId]);
                $rolesOld = $stmtRolesOld->fetchAll();
                foreach ($rolesOld as $r) {
                    if (strpos($r['template_file'], $oldFolderName . '/') === 0) {
                        $newTf = $expectedFolderName . '/' . substr($r['template_file'], strlen($oldFolderName . '/'));
                        $stmtUpd = $pdo->prepare("UPDATE event_roles SET template_file = ? WHERE id = ?");
                        $stmtUpd->execute([$newTf, $r['id']]);
                        $summary['roles_updated']++;
                    }
                }
            }
        }

        // 2. Reconcile all roles for this event against expected folder structure
        $stmtRoles = $pdo->prepare("SELECT id, template_file FROM event_roles WHERE event_id = ?");
        $stmtRoles->execute([$eventId]);
        $roles = $stmtRoles->fetchAll();

        foreach ($roles as $role) {
            $tf = $role['template_file'];
            if (empty($tf)) continue;

            if (strpos($tf, '/') !== false) {
                list($currentFolder, $filename) = explode('/', $tf, 2);
                if ($currentFolder !== $expectedFolderName) {
                    $srcDir = $tplBaseDir . $currentFolder . '/';
                    $srcFile = $srcDir . $filename;
                    $destFile = $expectedDir . $filename;

                    if (!is_dir($expectedDir)) {
                        @mkdir($expectedDir, 0777, true);
                    }

                    $finalFilename = $filename;
                    if (file_exists($srcFile)) {
                        if (file_exists($destFile)) {
                            if (md5_file($srcFile) === md5_file($destFile)) {
                                @unlink($srcFile);
                            } else {
                                $finalFilename = getUniqueFilename($expectedDir, $filename);
                                @rename($srcFile, $expectedDir . $finalFilename);
                                $summary['files_moved']++;
                            }
                        } else {
                            if (@rename($srcFile, $destFile)) {
                                $summary['files_moved']++;
                            }
                        }
                    }

                    // Clean up src directory if empty
                    if (is_dir($srcDir)) {
                        $rem = array_diff(@scandir($srcDir) ?: [], ['.', '..']);
                        if (empty($rem)) {
                            if (@rmdir($srcDir)) {
                                $summary['directories_removed']++;
                            }
                        }
                    }

                    // Update DB record
                    $newTemplateFile = $expectedFolderName . '/' . $finalFilename;
                    if ($newTemplateFile !== $tf) {
                        $stmtUpd = $pdo->prepare("UPDATE event_roles SET template_file = ? WHERE id = ?");
                        $stmtUpd->execute([$newTemplateFile, $role['id']]);
                        $summary['roles_updated']++;
                    }
                }
            }
        }

        // 3. Known legacy aliases check (e.g. Devs_Dummy_Event -> DCW_Dummy_Testing_Event)
        $legacyAliases = [
            'DCW_Dummy_Testing_Event' => ['Devs_Dummy_Event', 'Devs_Dummy', 'DCW_Dummy']
        ];
        if (isset($legacyAliases[$expectedFolderName])) {
            foreach ($legacyAliases[$expectedFolderName] as $legacyFolder) {
                $legacyDir = $tplBaseDir . $legacyFolder . '/';
                if (is_dir($legacyDir)) {
                    if (!is_dir($expectedDir)) {
                        @mkdir($expectedDir, 0777, true);
                    }
                    $items = @scandir($legacyDir) ?: [];
                    foreach ($items as $item) {
                        if ($item === '.' || $item === '..') continue;
                        $src = $legacyDir . $item;
                        if (is_file($src)) {
                            $destFilename = file_exists($expectedDir . $item) ? getUniqueFilename($expectedDir, $item) : $item;
                            if (@rename($src, $expectedDir . $destFilename)) {
                                $summary['files_moved']++;
                                // Update any roles still referencing this legacy path
                                $stmtUpd = $pdo->prepare("UPDATE event_roles SET template_file = ? WHERE event_id = ? AND template_file = ?");
                                $stmtUpd->execute([$expectedFolderName . '/' . $destFilename, $eventId, $legacyFolder . '/' . $item]);
                            }
                        }
                    }
                    $rem = array_diff(@scandir($legacyDir) ?: [], ['.', '..']);
                    if (empty($rem)) {
                        if (@rmdir($legacyDir)) {
                            $summary['directories_removed']++;
                        }
                    }
                }
            }
        }

        return $summary;
    }
}


if (!function_exists('extractPdfColorPalette')) {
    /**
     * Extract a dominant color palette from a PDF's raw content streams (issue #90).
     *
     * PDFs store vector fills/strokes as content-stream color operators
     * ("r g b rg" for RGB, "c m y k k" for CMYK, both 0-1 ranges). This decompresses
     * each content stream (FlateDecode, via core PHP zlib — no Imagick/Ghostscript,
     * so it stays compatible with plain shared hosting) and counts color operator
     * occurrences, returning the most frequent as #RRGGBB.
     *
     * Only finds colors from vector-drawn content — a template that's a single
     * flattened/scanned image has no color operators to find, so this returns [].
     *
     * @param  string $pdfPath Absolute path to the PDF file.
     * @param  int    $limit   Max colors to return.
     * @return string[] Hex colors (#RRGGBB), most frequent first.
     */
    function extractPdfColorPalette(string $pdfPath, int $limit = 6): array {
        if (!is_file($pdfPath)) {
            return [];
        }
        $raw = @file_get_contents($pdfPath);
        if ($raw === false) {
            return [];
        }

        $counts = [];

        if (!preg_match_all('/stream\r?\n(.*?)endstream/s', $raw, $streams)) {
            return [];
        }

        foreach ($streams[1] as $streamData) {
            $decoded = @gzuncompress($streamData);
            if ($decoded === false) {
                $decoded = @gzinflate(substr($streamData, 2));
            }
            $content = $decoded !== false ? $decoded : $streamData;

            if (preg_match_all('/([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+(rg|RG)\b/', $content, $m, PREG_SET_ORDER)) {
                foreach ($m as $match) {
                    $hex = pdfRgbToHex((float)$match[1], (float)$match[2], (float)$match[3]);
                    if ($hex !== null) {
                        $counts[$hex] = ($counts[$hex] ?? 0) + 1;
                    }
                }
            }

            if (preg_match_all('/([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+(k|K)\b/', $content, $m, PREG_SET_ORDER)) {
                foreach ($m as $match) {
                    [$r, $g, $b] = pdfCmykToRgb((float)$match[1], (float)$match[2], (float)$match[3], (float)$match[4]);
                    $hex = pdfRgbToHex($r, $g, $b);
                    if ($hex !== null) {
                        $counts[$hex] = ($counts[$hex] ?? 0) + 1;
                    }
                }
            }
        }

        // Drop near-white/near-black — backgrounds and text outlines, not useful "brand" colors.
        $counts = array_filter($counts, function ($hex) {
            return !pdfColorIsNearWhiteOrBlack($hex);
        }, ARRAY_FILTER_USE_KEY);

        arsort($counts);
        return array_slice(array_keys($counts), 0, $limit);
    }
}

if (!function_exists('pdfRgbToHex')) {
    function pdfRgbToHex(float $r, float $g, float $b): ?string {
        if ($r < 0 || $r > 1 || $g < 0 || $g > 1 || $b < 0 || $b > 1) {
            return null;
        }
        return sprintf('#%02X%02X%02X', (int)round($r * 255), (int)round($g * 255), (int)round($b * 255));
    }
}

if (!function_exists('pdfCmykToRgb')) {
    function pdfCmykToRgb(float $c, float $m, float $y, float $k): array {
        $r = 1 - min(1, $c * (1 - $k) + $k);
        $g = 1 - min(1, $m * (1 - $k) + $k);
        $b = 1 - min(1, $y * (1 - $k) + $k);
        return [$r, $g, $b];
    }
}

if (!function_exists('pdfColorIsNearWhiteOrBlack')) {
    function pdfColorIsNearWhiteOrBlack(string $hex): bool {
        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));
        $lum = ($r + $g + $b) / 3;
        return $lum > 245 || $lum < 12;
    }
}

if (!function_exists('sendAvailabilityEmail')) {
    /**
     * Sends an email notification to the participant that their certificate is available to claim.
     *
     * @param PDO $pdo
     * @param string $certId
     * @return array Array with success status and message/error.
     */
    function sendAvailabilityEmail($pdo, $certId) {
        // Fetch participant and event details
        $stmt = $pdo->prepare("
            SELECT ep.certificate_id, p.full_name, p.email, e.name as event_name, e.organization_id 
            FROM event_participants ep
            JOIN participants p ON ep.participant_id = p.id
            JOIN events e ON ep.event_id = e.id
            WHERE ep.certificate_id = ?
        ");
        $stmt->execute([$certId]);
        $certData = $stmt->fetch();

        if (!$certData || empty($certData['email'])) {
            return ['success' => false, 'message' => 'Invalid certificate or missing recipient email.'];
        }

        $recipientEmail = $certData['email'];
        $fullName = $certData['full_name'];
        $eventName = $certData['event_name'];

        // Determine portal root URL dynamically
        $portalUrl = adminPortalBaseUrl();
        // Brand the email for the organization that issued the certificate.
        $brand = org_email_branding(get_organization($pdo, (int)($certData['organization_id'] ?? 0)), $portalUrl, __DIR__);
        $orgName = $brand['name'];
        $orgUrl = $brand['home_url'];
        $logoUrl = $brand['logo_url'];

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

        try {
            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'base64';
            $mail->isSMTP();
            $mail->Host = $_ENV['SMTP_HOST'];
            $mail->SMTPAuth = filter_var($_ENV['SMTP_AUTH'], FILTER_VALIDATE_BOOLEAN);
            $mail->Username = $_ENV['SMTP_USER'];
            $mail->Password = $_ENV['SMTP_PASS'];
            $mail->SMTPSecure = $_ENV['SMTP_SECURE'];
            $mail->Port = $_ENV['SMTP_PORT'];

            $mail->setFrom($_ENV['SMTP_USER'], $orgName);
            $mail->addAddress($recipientEmail, $fullName);
            $mail->isHTML(true);
            $mail->Subject = __('email.notification.subject', ['event' => $eventName]);

            $mail->Body = '
            <!DOCTYPE html>
            <html lang="' . htmlspecialchars(i18n_get_lang(), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" dir="' . i18n_get_dir() . '">
            <head>
                <meta charset="utf-8">
                <style>
                    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f4f6f8; margin: 0; padding: 0; -webkit-font-smoothing: antialiased; }
                    .email-wrapper { max-width: 600px; margin: 40px auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.02); }
                    .email-header { background-color: #106b9a; padding: 32px 24px; text-align: center; }
                    .email-header img { height: 50px; width: auto; }
                    .email-body { padding: 40px 32px; color: #1e293b; line-height: 1.6; }
                    h1 { font-size: 22px; color: #0f172a; margin-top: 0; font-weight: 700; }
                    p { font-size: 15px; color: #475569; margin-bottom: 24px; }
                    .btn-portal { display: inline-block; background-color: #106b9a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 8px; font-size: 15px; font-weight: 600; text-align: center; }
                    .email-footer { background-color: #0f172a; padding: 24px; text-align: center; font-size: 12px; color: #94a3b8; }
                    .email-footer a { color: #38bdf8; text-decoration: none; }
                </style>
            </head>
            <body>
                <div class="email-wrapper">
                    <div class="email-header">
                        ' . ($logoUrl
                            ? '<img src="' . htmlspecialchars($logoUrl) . '" alt="' . htmlspecialchars($orgName) . ' Logo">'
                            : '<span style="color: #ffffff; font-size: 22px; font-weight: 700;">' . htmlspecialchars($orgName) . '</span>') . '
                    </div>
                    <div class="email-body">
                        <h1>' . htmlspecialchars(__('email.notification.heading', ['name' => $fullName])) . '</h1>
                        <p>' . htmlspecialchars(__('email.notification.body', ['event' => $eventName, 'org' => $orgName])) . '</p>
                        <p>' . htmlspecialchars(__('email.notification.instructions')) . '</p>
                        
                        <div style="text-align: center; margin: 32px 0;">
                            <a href="' . htmlspecialchars($portalUrl) . '" target="_blank" class="btn-portal">
                                ' . htmlspecialchars(__('email.notification.btn-portal')) . '
                            </a>
                        </div>
                        
                        <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 32px 0;">
                        <p style="font-size: 13px; color: #64748b; margin: 0;">' . htmlspecialchars(__('email.notification.disclaimer', ['email' => $recipientEmail])) . '</p>
                    </div>
                    <div class="email-footer">
                        ' . __('email.common.footer.copyright', ['year' => date('Y'), 'org' => '<a href="' . htmlspecialchars($orgUrl) . '">' . htmlspecialchars($orgName) . '</a>']) . '
                    </div>
                </div>
            </body>
            </html>';

            $mail->AltBody = "Hello {$fullName},\n\nYour certificate for {$eventName} is now available on the {$orgName} Certificate Portal:\n{$portalUrl}\n\nPlease use your registered email address ({$recipientEmail}) to claim your certificate.";

            $mail->send();
            
            // Log success to email_logs
            $stmtLog = $pdo->prepare("INSERT INTO email_logs (certificate_id, recipient_email, status, trigger_type, error_message) VALUES (?, ?, 'Success', 'notification', NULL)");
            $stmtLog->execute([$certId, $recipientEmail]);

            // Update event_participants.notification_sent status
            $stmtUpdate = $pdo->prepare("UPDATE event_participants SET notification_sent = 1 WHERE certificate_id = ?");
            $stmtUpdate->execute([$certId]);

            return ['success' => true, 'message' => 'Notification email sent successfully.'];
        } catch (\Exception $e) {
            $errorMsg = $mail->ErrorInfo ?: $e->getMessage();
            
            // Log failure to email_logs
            $stmtLog = $pdo->prepare("INSERT INTO email_logs (certificate_id, recipient_email, status, trigger_type, error_message) VALUES (?, ?, 'Failed', 'notification', ?)");
            $stmtLog->execute([$certId, $recipientEmail, $errorMsg]);

            return ['success' => false, 'message' => 'Mail dispatch failed: ' . $errorMsg];
        }
    }
}

if (!function_exists('adminPortalBaseUrl')) {
    /**
     * Builds the public base URL of the portal (works from the /admin directory too).
     *
     * Prefers PORTAL_BASE_URL from the environment. Falling back to the request
     * means trusting the client-supplied Host header, so anything built on top of
     * this (notably password reset links, which carry a single-use token) could be
     * pointed at an attacker's domain by sending a forged Host. Set PORTAL_BASE_URL
     * in .env on any internet-facing install.
     *
     * @return string e.g. https://example.org/certs
     */
    function adminPortalBaseUrl() {
        if (!empty($_ENV['PORTAL_BASE_URL'])) {
            return rtrim(trim($_ENV['PORTAL_BASE_URL']), '/');
        }

        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
        $baseDir = str_replace('\\', '/', dirname($_SERVER['PHP_SELF']));
        // Strip the /admin segment so links point at the portal root.
        $portalDir = preg_replace('/\/admin(\/|$)/', '/', $baseDir);
        $portalDir = rtrim($portalDir, '/');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $protocol . $host . $portalDir;
    }
}

if (!function_exists('sendAdminResetEmail')) {
    /**
     * Emails a password-reset link to an admin user.
     *
     * @param string $recipientEmail
     * @param string $username
     * @param string $resetUrl   Fully-qualified reset link (includes the raw token).
     * @param array|null $org    The admin's organization, or null for a super admin (deployment branding).
     * @return array{success: bool, message: string}
     */
    function sendAdminResetEmail($recipientEmail, $username, $resetUrl, $pdo = null, ?array $org = null) {
        if ($pdo === null) {
            global $pdo;
        }
        $portalUrl = adminPortalBaseUrl();
        $brand = org_email_branding($org, $portalUrl, __DIR__);
        $orgName = $brand['name'];
        $orgUrl = $brand['home_url'];
        $logoUrl = $brand['logo_url'];

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

        try {
            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'base64';
            $mail->isSMTP();
            $mail->Host = $_ENV['SMTP_HOST'];
            $mail->SMTPAuth = filter_var($_ENV['SMTP_AUTH'], FILTER_VALIDATE_BOOLEAN);
            $mail->Username = $_ENV['SMTP_USER'];
            $mail->Password = $_ENV['SMTP_PASS'];
            $mail->SMTPSecure = $_ENV['SMTP_SECURE'];
            $mail->Port = $_ENV['SMTP_PORT'];

            $mail->setFrom($_ENV['SMTP_USER'], $orgName);
            $mail->addAddress($recipientEmail, $username);
            $mail->isHTML(true);
            $mail->Subject = __('email.password-reset.subject', ['org' => $orgName]);

            $mail->Body = '
            <!DOCTYPE html>
            <html lang="' . htmlspecialchars(i18n_get_lang(), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" dir="' . i18n_get_dir() . '">
            <head>
                <meta charset="utf-8">
                <style>
                    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f4f6f8; margin: 0; padding: 0; -webkit-font-smoothing: antialiased; }
                    .email-wrapper { max-width: 600px; margin: 40px auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px rgba(0,0,0,0.02); }
                    .email-header { background-color: #106b9a; padding: 32px 24px; text-align: center; }
                    .email-header img { height: 50px; width: auto; }
                    .email-body { padding: 40px 32px; color: #1e293b; line-height: 1.6; }
                    h1 { font-size: 22px; color: #0f172a; margin-top: 0; font-weight: 700; }
                    p { font-size: 15px; color: #475569; margin-bottom: 24px; }
                    .btn-portal { display: inline-block; background-color: #106b9a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 8px; font-size: 15px; font-weight: 600; text-align: center; }
                    .email-footer { background-color: #0f172a; padding: 24px; text-align: center; font-size: 12px; color: #94a3b8; }
                    .email-footer a { color: #38bdf8; text-decoration: none; }
                </style>
            </head>
            <body>
                <div class="email-wrapper">
                    <div class="email-header">
                        ' . ($logoUrl
                            ? '<img src="' . htmlspecialchars($logoUrl) . '" alt="' . htmlspecialchars($orgName) . ' Logo">'
                            : '<span style="color: #ffffff; font-size: 22px; font-weight: 700;">' . htmlspecialchars($orgName) . '</span>') . '
                    </div>
                    <div class="email-body">
                        <h1>' . htmlspecialchars(__('email.password-reset.heading')) . '</h1>
                        <p>' . htmlspecialchars(__('email.password-reset.body', ['username' => $username, 'org' => $orgName])) . '</p>
                        <p>' . htmlspecialchars(__('email.password-reset.instructions', ['minutes' => 60])) . '</p>
                        <div style="text-align: center; margin: 32px 0;">
                            <a href="' . htmlspecialchars($resetUrl) . '" target="_blank" class="btn-portal">' . htmlspecialchars(__('email.password-reset.btn-reset')) . '</a>
                        </div>
                        <hr style="border: 0; border-top: 1px solid #e2e8f0; margin: 32px 0;">
                        <p style="font-size: 13px; color: #64748b; margin: 0;">' . htmlspecialchars(__('email.password-reset.disclaimer')) . '</p>
                    </div>
                    <div class="email-footer">
                        ' . __('email.common.footer.copyright', ['year' => date('Y'), 'org' => '<a href="' . htmlspecialchars($orgUrl) . '">' . htmlspecialchars($orgName) . '</a>']) . '
                    </div>
                </div>
            </body>
            </html>';

            $mail->AltBody = "Hello {$username},\n\nReset your {$orgName} Admin password using this link (valid for 60 minutes):\n{$resetUrl}\n\nIf you did not request this, ignore this email.";

            $mail->send();

            // Log success to email_logs
            if (isset($pdo) && $pdo instanceof PDO) {
                try {
                    $stmtLog = $pdo->prepare("INSERT INTO email_logs (certificate_id, recipient_email, status, trigger_type, error_message) VALUES (NULL, ?, 'Success', 'password_reset', NULL)");
                    $stmtLog->execute([$recipientEmail]);
                } catch (\Exception $e) {}
            }

            return ['success' => true, 'message' => 'Reset email sent successfully.'];
        } catch (\Exception $e) {
            $errorMsg = $mail->ErrorInfo ?: $e->getMessage();

            // Log failure to email_logs
            if (isset($pdo) && $pdo instanceof PDO) {
                try {
                    $stmtLog = $pdo->prepare("INSERT INTO email_logs (certificate_id, recipient_email, status, trigger_type, error_message) VALUES (NULL, ?, 'Failed', 'password_reset', ?)");
                    $stmtLog->execute([$recipientEmail, $errorMsg]);
                } catch (\Exception $ignored) {}
            }

            return ['success' => false, 'message' => 'Mail dispatch failed: ' . $errorMsg];
        }
    }
}

// =========================================================================
// Multi-Tenant Helpers (#147)
// =========================================================================

if (!function_exists('get_current_tenant_id')) {
    /**
     * Returns the active tenant (organization) ID for the current session.
     * Defaults to 1 (Deoband Community Wikimedia) if not set.
     *
     * @return int
     */
    function get_current_tenant_id(): int {
        if (isset($_SESSION['admin_org_id']) && (int)$_SESSION['admin_org_id'] > 0) {
            return (int)$_SESSION['admin_org_id'];
        }
        // Fail-closed guard: an authenticated org_admin without a valid tenant ID must not fall back to DCW
        if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true && isset($_SESSION['admin_role']) && $_SESSION['admin_role'] === 'org_admin') {
            return 0;
        }
        return 1;
    }
}

if (!function_exists('is_super_admin')) {
    /**
     * Determines whether the currently authenticated admin has global super-admin privileges.
     *
     * @return bool
     */
    function is_super_admin(): bool {
        if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
            return false;
        }
        return isset($_SESSION['admin_role']) && $_SESSION['admin_role'] === 'super_admin';
    }
}

if (!function_exists('verify_event_access')) {
    /**
     * Verifies that the current user/tenant has permission to access a specific event.
     * Returns the event record if access is authorized, or null if unauthorized / not found.
     *
     * @param PDO $pdo
     * @param int $eventId
     * @return array|null
     */
    function verify_event_access(PDO $pdo, int $eventId): ?array {
        if ($eventId <= 0) {
            return null;
        }

        $stmt = $pdo->prepare("SELECT * FROM events WHERE id = ?");
        $stmt->execute([$eventId]);
        $event = $stmt->fetch();

        if (!$event) {
            return null;
        }

        // Global super-admins have access across all organizations
        if (is_super_admin()) {
            return $event;
        }

        // Org admins can only access events matching their active organization
        $currentOrgId = get_current_tenant_id();
        if ((int)($event['organization_id'] ?? 1) === $currentOrgId) {
            return $event;
        }

        return null;
    }
}

if (!function_exists('get_organization')) {
    /**
     * Fetches organization details by ID.
     *
     * @param PDO $pdo
     * @param int $orgId
     * @return array|null
     */
    function get_organization(PDO $pdo, int $orgId): ?array {
        if ($orgId <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM organizations WHERE id = ?");
        $stmt->execute([$orgId]);
        $org = $stmt->fetch();
        return $org ?: null;
    }
}

if (!function_exists('verify_super_admin_passcode')) {
    /**
     * Timing-safe comparison of a submitted passcode against SUPER_ADMIN_PASSCODE.
     *
     * @param string $passcode
     * @return bool
     */
    function verify_super_admin_passcode(string $passcode): bool {
        return defined('SUPER_ADMIN_PASSCODE') && hash_equals((string)SUPER_ADMIN_PASSCODE, $passcode);
    }
}

if (!function_exists('tenant_scope_clause')) {
    /**
     * Returns a SQL condition scoping $column to the current tenant and appends
     * its bound value to $params. Super admins get '' (no restriction).
     * Defensive: an org admin with no resolvable tenant matches nothing.
     *
     * @param string $column
     * @param array  $params Bound values; the tenant id is appended here.
     * @return string
     */
    function tenant_scope_clause(string $column, array &$params): string {
        if (is_super_admin()) {
            return '';
        }
        $tenantId = get_current_tenant_id();
        if (empty($tenantId)) {
            return '1 = 0';
        }
        $params[] = $tenantId;
        return "$column = ?";
    }
}

if (!function_exists('admin_user_in_tenant')) {
    /**
     * IDOR guard: true only if the admin_users row belongs to the caller's tenant.
     * Super admins may access any user.
     *
     * @param PDO $pdo
     * @param int $userId
     * @return bool
     */
    function admin_user_in_tenant($pdo, $userId): bool {
        if (is_super_admin()) {
            return true;
        }
        $tenantId = get_current_tenant_id();
        if (empty($tenantId)) {
            return false;
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_users WHERE id = ? AND organization_id = ?");
        $stmt->execute([(int)$userId, $tenantId]);
        return $stmt->fetchColumn() > 0;
    }
}

if (!function_exists('sanitize_csv_cell')) {
    /**
     * Sanitizes a string for CSV export to prevent formula/CSV injection (SEC-03).
     * If the cell begins with =, +, -, @, \t, or \r, spreadsheet software could
     * interpret it as a formula. We prepend a single quote to force text interpretation.
     *
     * @param mixed $value
     * @return string
     */
    function sanitize_csv_cell($value): string {
        $str = (string)($value ?? '');
        if ($str === '') {
            return '';
        }
        $first = $str[0];
        if ($first === '=' || $first === '+' || $first === '-' || $first === '@' || $first === "\t" || $first === "\r") {
            return "'" . $str;
        }
        return $str;
    }
}

if (!function_exists('log_audit_action')) {
    /**
     * Audit Log Helper (tenant-aware: tags each row with the acting admin's organization).
     * Defensively catches exceptions so audit logging failures never break primary execution.
     *
     * @param PDO    $pdo
     * @param string $action
     * @param string $details
     * @return void
     */
    function log_audit_action($pdo, $action, $details = '') {
        if (!isset($_SESSION['admin_username']) || !($pdo instanceof PDO)) {
            return;
        }
        try {
            $stmt = $pdo->prepare("
                INSERT INTO audit_logs (admin_username, action_type, details, organization_id)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([
                $_SESSION['admin_username'],
                substr($action, 0, 50),
                substr($details, 0, 255),
                get_current_tenant_id()
            ]);
        } catch (\Exception $ignored) {}
    }
}

