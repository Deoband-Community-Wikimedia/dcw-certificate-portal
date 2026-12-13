<?php
require_once 'config.php';
revocation_ensure_schema($pdo);

$certId = trim($_GET['id'] ?? $_GET['cert'] ?? '');
if (!$certId && isset($_SERVER['PATH_INFO'])) {
    $certId = trim($_SERVER['PATH_INFO'], '/');
}

if (!$certId) {
    header("Location: index.php");
    exit;
}

$clientIp = otp_client_ip();
if (verification_is_rate_limited($pdo, $clientIp)) {
    verification_log_attempt($pdo, $certId, $clientIp, null, 'rate_limited');
    http_response_code(429);
    die(__('otp.error.rate-limited'));
}

$basePath = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
if ($basePath === '/')
    $basePath = '';

$stmt = $pdo->prepare("
    SELECT p.full_name, e.name as event_name, e.organization_id, e.category, e.custom_verification_text, e.certificate_issue_date, e.completion_date, e.description, e.partners, ep.created_at, ep.issue_date, ep.status, ep.revocation_reason, ep.revoked_at, er.role_name
    FROM event_participants ep
    JOIN participants p ON ep.participant_id = p.id
    JOIN events e ON ep.event_id = e.id
    LEFT JOIN event_roles er ON ep.role_id = er.id
    WHERE ep.certificate_id = ?
");
$stmt->execute([$certId]);
$certData = $stmt->fetch();

// Instead of a bare 404 with no explanation (issue #77), we still send a 404
// status code (correct for SEO/tooling) but render a proper, on-brand error
// page so visitors understand what happened and who to contact.
$notFound = !$certData;
// Revoked certificates (issue #159) are still "found", but must never be shown as valid.
$isRevoked = !$notFound && ($certData['status'] ?? 'active') === 'revoked';
if ($notFound) {
    verification_log_attempt($pdo, $certId, $clientIp, null, 'not_found');
    header("HTTP/1.0 404 Not Found");
} else {
    verification_log_attempt($pdo, $certId, $clientIp, null, $isRevoked ? 'revoked' : 'valid');
}

// Brand the page for the organization that issued this certificate. When the
// certificate is not found there is no organization, so the default one is used.
$certOrg = $notFound ? null : get_organization($pdo, (int)($certData['organization_id'] ?? 0));
$branding = org_page_branding($certOrg, $basePath, __DIR__, true);

if (!$notFound) {
    // Date priority: participant-specific issue_date > event-level certificate_issue_date > created_at fallback
    if (!empty($certData['issue_date'])) {
        $issueSource = $certData['issue_date'];
    } elseif (!empty($certData['certificate_issue_date'])) {
        $issueSource = $certData['certificate_issue_date'];
    } else {
        $issueSource = $certData['created_at'];
    }
    $issueDate = date('F j, Y', strtotime($issueSource));
    $roleName = $certData['role_name'] ? " as " . htmlspecialchars($certData['role_name']) : "";

    // Revocation display data (issue #159)
    $revokedDate = ($isRevoked && !empty($certData['revoked_at']))
        ? date('F j, Y', strtotime($certData['revoked_at']))
        : '';
    $metaPrefix = $isRevoked ? __('page.verify.revoked.meta-prefix') : 'Verified Credential';
    $metaDescription = $isRevoked
        ? __('page.verify.revoked.meta-description')
        : 'This official credential was securely issued. Verify the authenticity of this certificate online.';

    // Completion date is the date the participant actually finished the event and is
    // stored separately from the issue/creation dates (issue #59 review). It only
    // applies to events that certify completion (courses, internships), so it stays
    // blank when unset - we deliberately do NOT fall back to the issue date, which
    // is a different thing.
    $completionDate = !empty($certData['completion_date'])
        ? date('F j, Y', strtotime($certData['completion_date']))
        : '';

    // Combined verification text: custom text (or default) + partnership suffix if partners exist.
    // Consolidates what used to be two separate, overlapping .meta blocks (see issue #30).
    // Supported placeholders (issue #59): {name}, {event}, {category}, {issue_date}/{date}
    // (the credential issue date) and {completion_date} (course/internship completion date,
    // blank when not set).
    $categoryLabel = !empty($certData['category']) ? htmlspecialchars(event_category_label($certData['category'])) : '';
    if (!empty($certData['custom_verification_text'])) {
        $verificationText = str_replace(
            ['{name}', '{event}', '{category}', '{issue_date}', '{date}', '{completion_date}'],
            [
                htmlspecialchars($certData['full_name']),
                htmlspecialchars($certData['event_name']),
                $categoryLabel,
                $issueDate,
                $issueDate,
                $completionDate,
            ],
            htmlspecialchars($certData['custom_verification_text'])
        );
    } else {
        $verificationText = __('page.verify.default-statement', [
            'name' => htmlspecialchars($certData['full_name']),
            'event' => htmlspecialchars($certData['event_name']),
        ]);
        if (!empty($certData['partners'])) {
            $orgName = $branding['name'];
            $verificationText .= " " . __('page.verify.default-statement.partnership', [
                'org' => htmlspecialchars($orgName),
                'partners' => htmlspecialchars($certData['partners']),
            ]);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(i18n_get_lang(), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" dir="<?= i18n_get_dir() ?>">

<head>
    <link rel="icon" href="<?= htmlspecialchars($branding['logo']) ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php i18n_lang_switcher_css(); ?>
    <?php if ($notFound): ?>
        <title><?= __e('page.verify.not-found') ?> - <?= htmlspecialchars($branding['name']) ?></title>
        <meta name="description" content="This certificate ID could not be recognized by our verification system.">
        <meta name="robots" content="noindex">
    <?php else: ?>
        <title>Credential Verification - <?= htmlspecialchars($certData['full_name']) ?> - <?= htmlspecialchars($branding['name']) ?>
        </title>
        <meta name="title"
            content="<?= htmlspecialchars($metaPrefix) ?>: <?= htmlspecialchars($certData['full_name']) ?> - <?= htmlspecialchars($certData['event_name']) ?>">
        <meta name="description"
            content="<?= htmlspecialchars($metaDescription) ?>">
        <meta property="og:type" content="website">
        <meta property="og:url" content="https://<?= htmlspecialchars($_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']) ?>">
        <meta property="og:title"
            content="<?= htmlspecialchars($metaPrefix) ?>: <?= htmlspecialchars($certData['full_name']) ?> - <?= htmlspecialchars($certData['event_name']) ?>">
        <meta property="og:description"
            content="<?= htmlspecialchars($metaDescription) ?>">
        <?php
        // Crawlers cannot read the neutral placeholder logo, so only a real logo is offered.
        $thumbnailUrl = ($branding['has_logo'] || $branding['is_default'])
            ? "https://" . htmlspecialchars($_SERVER['HTTP_HOST']) . $branding['logo']
            : null;
        // Revoked certificates never get a rendered certificate preview, only the logo.
        if (!$isRevoked && defined('DYNAMIC_THUMBNAILS_ENABLED') && DYNAMIC_THUMBNAILS_ENABLED) {
            $thumbnailUrl = "https://" . htmlspecialchars($_SERVER['HTTP_HOST']) . $basePath . "/thumbnail.php?id=" . urlencode($certId);
        }
        ?>
        <?php if ($thumbnailUrl): ?>
        <meta property="og:image" content="<?= $thumbnailUrl ?>">
        <?php endif; ?>

        <meta property="twitter:card" content="summary_large_image">
        <meta property="twitter:url"
            content="https://<?= htmlspecialchars($_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']) ?>">
        <meta property="twitter:title"
            content="<?= htmlspecialchars($metaPrefix) ?>: <?= htmlspecialchars($certData['full_name']) ?> - <?= htmlspecialchars($certData['event_name']) ?>">
        <meta property="twitter:description"
            content="<?= htmlspecialchars($metaDescription) ?>">
        <?php if ($thumbnailUrl): ?>
        <meta property="twitter:image" content="<?= $thumbnailUrl ?>">
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$notFound && !$isRevoked): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
    <?php endif; ?>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap');

        :root {
            --primary-color: #106b9a;
            --primary-hover: #0c567a;
            --success-color: #059669;
            --background: #f4f6f8;
            --card-bg: #ffffff;
            --text-color: #1e293b;
            --border-color: #e2e8f0;
        }

        body {
            margin: 0;
            padding: 0;
            font-family: 'Inter', sans-serif;
            background-color: var(--background);
            color: var(--text-color);
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        .site-header {
            background-color: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            padding: 12px 24px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
            position: sticky;
            top: 0;
            z-index: 100;
        }

        .header-container {
            max-width: 1000px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .header-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .brand-link {
            display: flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            color: var(--primary-color);
        }

        .brand-logo {
            height: 40px;
            width: auto;
        }

        .brand-name {
            font-size: 18px;
            font-weight: 700;
            letter-spacing: -0.01em;
            color: #0f172a;
        }

        .portal-badge {
            background-color: #f1f5f9;
            color: var(--primary-color);
            font-size: 11px;
            font-weight: 600;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .header-nav {
            display: flex;
            gap: 20px;
        }

        .header-nav a {
            text-decoration: none;
            color: #475569;
            font-size: 14px;
            font-weight: 500;
            transition: color 0.2s ease;
        }

        .header-nav a:hover {
            color: var(--primary-color);
        }

        .main-wrapper {
            display: flex;
            gap: 30px;
            align-items: stretch;
            justify-content: center;
            width: 100%;
            max-width: 1000px;
            margin: 50px auto;
            padding: 0 20px;
            box-sizing: border-box;
            flex: 1;
        }

        .error-wrapper {
            display: flex;
            justify-content: center;
            align-items: flex-start;
            width: 100%;
            max-width: 600px;
            margin: 60px auto;
            padding: 0 20px;
            box-sizing: border-box;
            flex: 1;
        }

        @media (max-width: 768px) {
            .main-wrapper {
                flex-direction: column;
                margin: 30px auto;
                align-items: stretch;
            }

            .header-container {
                flex-direction: column;
                text-align: center;
            }

            .header-brand {
                flex-direction: column;
                align-items: center;
                gap: 8px;
            }

            .header-nav {
                justify-content: center;
                width: 100%;
                border-top: 1px solid #f1f5f9;
                padding-top: 10px;
            }

            .footer-brand {
                flex-direction: column;
                align-items: center;
                text-align: center;
            }

            .footer-middle {
                flex-direction: column;
                gap: 15px;
                text-align: center;
            }

            .footer-links {
                justify-content: center;
            }
        }

        @media (min-width: 769px) {
            .preview-container {
                display: flex;
                flex-direction: column;
                gap: 20px;
            }

            .event-description-box {
                margin-bottom: 0;
            }

            .details-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 16px 20px;
            }

            .details-grid .detail-row {
                margin-bottom: 0;
            }

            .preview-heading {
                text-align: left;
            }
        }

        .container {
            background-color: var(--card-bg);
            padding: 40px;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.03);
            width: 100%;
            box-sizing: border-box;
            flex: 1;
        }

        .preview-container {
            flex: 1.5;
            background-color: #f8fafc;
        }

        .preview-box {
            width: 100%;
            border-radius: 8px;
            border: 1.5px solid var(--border-color);
            background: #ffffff;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 300px;
            overflow: hidden;
        }

        canvas#pdf-preview {
            width: 100%;
            height: auto;
            display: block;
        }

        h1 {
            color: #0f172a;
            margin-top: 0;
            margin-bottom: 8px;
            font-size: 24px;
            font-weight: 700;
            letter-spacing: -0.02em;
            text-align: center;
        }

        .verification-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #ecfdf5;
            color: var(--success-color);
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 14px;
            margin-bottom: 24px;
            border: 1.5px solid #a7f3d0;
            width: 100%;
            box-sizing: border-box;
        }

        .error-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #fef2f2;
            color: #dc2626;
            padding: 10px 16px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 14px;
            margin-bottom: 24px;
            border: 1.5px solid #fecaca;
            width: 100%;
            box-sizing: border-box;
        }

        /* Revocation notice (issue #159) */
        .revoked-banner {
            background: #fef2f2;
            border: 2px solid #dc2626;
            color: #991b1b;
            border-radius: 8px;
            padding: 16px 18px;
            margin-bottom: 24px;
            line-height: 1.6;
            font-size: 15px;
        }

        .revoked-banner .revoked-title {
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 6px;
        }

        .revoked-banner .revoked-meta {
            font-size: 14px;
            margin-top: 8px;
        }

        .meta {
            font-size: 15px;
            color: #64748b;
            margin-bottom: 30px;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 24px;
            line-height: 1.6;
            text-align: center;
            padding-top: 30px;
        }

        .detail-row {
            display: flex;
            flex-direction: column;
            margin-bottom: 20px;
        }

        .detail-label {
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #94a3b8;
            font-weight: 600;
            margin-bottom: 6px;
        }

        .detail-value {
            font-size: 16px;
            color: #1e293b;
            font-weight: 600;
        }

        .btn-primary {
            display: inline-flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            background-color: var(--primary-color);
            color: white;
            padding: 16px 24px;
            border-radius: 8px;
            font-size: 16px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            margin-top: 24px;
            text-align: center;
            width: 100%;
            box-sizing: border-box;
            transition: all 0.2s ease;
            border: none;
        }

        .btn-primary:hover {
            background-color: var(--primary-hover);
            transform: translateY(-1px);
            box-shadow: 0 4px 6px rgba(16, 107, 154, 0.2);
        }

        .btn-primary:active {
            transform: translateY(0);
        }

        /* Premium Footer Styling */
        .site-footer {
            background-color: #0f172a;
            color: #94a3b8;
            padding: 40px 20px 30px;
            border-top: 1px solid #1e293b;
            margin-top: auto;
            font-size: 14px;
        }

        .footer-container {
            max-width: 1000px;
            margin: 0 auto;
            display: flex;
            flex-direction: column;
            gap: 30px;
        }

        .footer-brand {
            display: flex;
            align-items: flex-start;
            gap: 20px;
        }

        .footer-logo {
            height: 60px;
            width: auto;
            background: #ffffff;
            padding: 4px;
            border-radius: 8px;
            flex-shrink: 0;
        }

        .footer-blurb {
            line-height: 1.6;
            color: #cbd5e1;
        }

        .footer-blurb a {
            color: #38bdf8;
            text-decoration: none;
            font-weight: 500;
        }

        .footer-blurb a:hover {
            text-decoration: underline;
        }

        .footer-middle {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
            border-top: 1px solid #1e293b;
            border-bottom: 1px solid #1e293b;
            padding: 20px 0;
        }

        .footer-socials {
            display: flex;
            gap: 15px;
        }

        .footer-socials a {
            color: #94a3b8;
            transition: color 0.2s ease, transform 0.2s ease;
        }

        .footer-socials a:hover {
            color: #ffffff;
            transform: translateY(-2px);
        }

        .footer-links {
            display: flex;
            gap: 20px;
            flex-wrap: wrap;
        }

        .footer-links a {
            color: #94a3b8;
            text-decoration: none;
            font-weight: 500;
            transition: color 0.2s ease;
        }

        .footer-links a:hover {
            color: #ffffff;
        }

        .footer-bottom {
            text-align: center;
            font-size: 13px;
            color: #64748b;
        }

        .footer-bottom a {
            color: #38bdf8;
            text-decoration: none;
            font-weight: 500;
        }

        .footer-bottom a:hover {
            text-decoration: underline;
        }
    </style>
</head>

<body>

    <header class="site-header">
        <div class="header-container">
            <div class="header-brand">
                <a href="<?= htmlspecialchars($branding['url']) ?>" class="brand-link">
                    <img src="<?= htmlspecialchars($branding['logo']) ?>" alt="" class="brand-logo">
                    <span class="brand-name"><?= htmlspecialchars($branding['name']) ?></span>
                </a>
                <span class="portal-badge"><?= __e('site.portal-badge') ?></span>
            </div>
            <nav class="header-nav">
                <?= org_nav_html($branding) ?>
            </nav>
            <?php i18n_lang_switcher(); ?>
        </div>
    </header>

    <?php if ($notFound): ?>

    <div class="error-wrapper">
        <div class="container" style="text-align: center;">
            <h1><?= __e('page.verify.not-found') ?></h1>

            <div class="error-badge">
                <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/></svg>
                <?= __e('page.verify.not-found'  ) ?>
            </div>

            <p style="font-size: 15px; color: #64748b; line-height: 1.6; margin-bottom: 24px;">
                We couldn't find a certificate matching the ID below. It may have been mistyped, or it might not exist in our records.
            </p>

            <div class="detail-row" style="text-align: center; margin-bottom: 30px;">
                <div class="detail-label"><?= __e('page.verify.label.cert-id') ?></div>
                <div class="detail-value" style="font-family: monospace; font-size: 15px; background: #f1f5f9; padding: 6px 10px; border-radius: 6px; display: inline-block; width: fit-content; margin: 4px auto 0; border: 1px solid var(--border-color);">
                    <?= htmlspecialchars($certId) ?>
                </div>
            </div>

            <p style="font-size: 14px; color: #64748b; line-height: 1.6; margin-bottom: 24px;">
                <?= __e('page.verify.error.contact-prefix') ?>
                <a href="mailto:<?= ORG_EMAIL_MODERATOR ?>" style="color: var(--primary-color); text-decoration: none; font-weight: 500;"><?= ORG_EMAIL_MODERATOR ?></a>.
            </p>

            <a href="<?= $basePath ?>/index.php" class="btn-primary">
                <?= __e('page.success.back') ?>
            </a>
        </div>
    </div>

    <?php else: ?>

    <div class="main-wrapper">
        <div class="container preview-container">
            <h1 class="preview-heading"><?= $isRevoked ? __e('page.verify.revoked.heading') : __e('page.verify.valid') ?></h1>

            <?php if ($isRevoked): ?>
                <div class="revoked-banner" role="alert">
                    <div class="revoked-title">&#9888; <?= __e('page.verify.revoked.title') ?></div>
                    <div><?= __e('page.verify.revoked.body') ?></div>
                    <?php if ($revokedDate): ?>
                        <div class="revoked-meta"><strong><?= __e('page.verify.revoked.date-label') ?>:</strong> <?= htmlspecialchars($revokedDate) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($certData['revocation_reason'])): ?>
                        <div class="revoked-meta"><strong><?= __e('page.verify.revoked.reason-label') ?>:</strong> <?= htmlspecialchars($certData['revocation_reason']) ?></div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="verification-badge">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor">
                        <path
                            d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10 10-4.5 10-10S17.5 2 12 2zm-1.8 15.4L6 13.2l1.4-1.4 2.8 2.8 7.6-7.6 1.4 1.4-9 9z" />
                    </svg>
                    <?= __e('page.verify.valid') ?>
                </div>

                <div class="preview-box">
                    <canvas id="pdf-preview"></canvas>
                </div>
            <?php endif; ?>

            <?php if (!empty($certData['description'])): ?>
                <div class="event-description-box"
                    style="background: #f8fafc; border: 1px solid var(--border-color); border-radius: 8px; padding: 16px; font-size: 15px; color: #475569; line-height: 1.6;">
                    <strong><?= __e('page.verify.about-event') ?></strong><br>
                    <?= nl2br(htmlspecialchars($certData['description'])) ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="container">
            <h1 class="preview-heading" style="margin-bottom: 32px;"><?= __e('page.verify.issued-to') ?></h1>

            <div class="detail-row" style="text-align: center;">
                <div class="detail-value" style="font-size: 18px; color: var(--primary-color); font-weight: 700;">
                    <?= htmlspecialchars($certData['full_name']) ?></div>
            </div>

            <div class="details-grid">
                <div class="detail-row">
                    <div class="detail-label"><?= __e('page.verify.label.cert-id') ?></div>
                    <div class="detail-value"
                        style="font-family: monospace; font-size: 15px; background: #f1f5f9; padding: 6px 10px; border-radius: 6px; display: inline-block; width: fit-content; border: 1px solid var(--border-color);">
                        <?= htmlspecialchars($certId) ?></div>
                </div>

                <div class="detail-row">
                    <div class="detail-label"><?= __e('page.verify.event') ?></div>
                    <div class="detail-value"><?= htmlspecialchars($certData['event_name']) ?></div>
                </div>

                <?php if ($roleName): ?>
                    <div class="detail-row">
                        <div class="detail-label"><?= __e('page.verify.role') ?></div>
                        <div class="detail-value"><?= htmlspecialchars($certData['role_name']) ?></div>
                    </div>
                <?php endif; ?>

                <div class="detail-row">
                    <div class="detail-label"><?= __e('page.verify.issued-date') ?></div>
                    <div class="detail-value"><?= $issueDate ?></div>
                </div>
            </div>

            <?php if (!$isRevoked): ?>
                <div class="event-description-box"
                    style="background: #f8fafc; border: 1px solid var(--border-color); border-radius: 8px; padding: 16px; font-size: 15px; color: #475569; line-height: 1.6; margin-bottom: 24px;">
                    <strong><?= __e('page.verify.statement') ?></strong><br>
                    <?= $verificationText ?>
                </div>

                <a href="<?= $basePath ?>/download.php?id=<?= htmlspecialchars($certId) ?>" class="btn-primary">
                    <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor">
                        <path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z" />
                    </svg>
                    <?= __e('page.verify.download') ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$isRevoked): ?>
    <script>
        const pdfUrl = '<?= $basePath ?>/download.php?id=<?= htmlspecialchars($certId) ?>&preview=1';
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.worker.min.js';

        pdfjsLib.getDocument(pdfUrl).promise.then(pdf => {
            pdf.getPage(1).then(page => {
                const canvas = document.getElementById('pdf-preview');
                const ctx = canvas.getContext('2d');

                const viewport = page.getViewport({ scale: 2.0 });
                canvas.width = viewport.width;
                canvas.height = viewport.height;

                page.render({
                    canvasContext: ctx,
                    viewport: viewport
                });
            });
        }).catch(err => {
            console.error("Error loading PDF preview:", err);
            document.getElementById('pdf-preview').style.display = 'none';
        });
    </script>
    <?php endif; ?>

    <?php endif; ?>

    <?= org_footer_html($branding) ?>
</body>

</html>