<?php
require_once 'config.php';
revocation_ensure_schema($pdo);

if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit;
}

$certId = trim($_GET['id']);

if (!otp_is_claim_authorized($certId)) {
    header("Location: index.php?error=" . urlencode(__('otp.error.unauthorized-access')));
    exit;
}

$stmt = $pdo->prepare("
    SELECT p.full_name, e.name as event_name, e.linkedin_caption, e.certificate_issue_date, e.organization_id, ep.created_at, ep.status
    FROM event_participants ep
    JOIN participants p ON ep.participant_id = p.id
    JOIN events e ON ep.event_id = e.id
    WHERE ep.certificate_id = ?
");
$stmt->execute([$certId]);
$certData = $stmt->fetch();

if (!$certData) {
    die(__('page.download.error.not-found'));
}

// Revoked certificates (issue #159): no download/share page, show the public revocation notice instead.
if (($certData['status'] ?? 'active') === 'revoked') {
    header("Location: verify.php?id=" . urlencode($certId));
    exit;
}

$verifyUrl = adminPortalBaseUrl() . '/verify/' . $certId;

$eventName = urlencode($certData['event_name']);
$issueSource = !empty($certData['certificate_issue_date']) ? $certData['certificate_issue_date'] : $certData['created_at'];
$issueYear = date('Y', strtotime($issueSource));
$issueMonth = date('n', strtotime($issueSource));

$eventOrg = get_organization($pdo, (int)($certData['organization_id'] ?? 1));
$organizationId = !empty($eventOrg['linkedin_org_id']) ? $eventOrg['linkedin_org_id'] : '92536649';

$linkedInAddUrl = "https://www.linkedin.com/profile/add?startTask=CERTIFICATION_NAME&name={$eventName}&organizationId={$organizationId}&issueYear={$issueYear}&issueMonth={$issueMonth}&certUrl=" . urlencode($verifyUrl) . "&certId=" . urlencode($certId);
$dbCaption = $certData['linkedin_caption'] ?? '';
$customCaption = trim($dbCaption) !== '' ? str_replace(['{EVENT_NAME}', '{URL}'], [$certData['event_name'], $verifyUrl], $dbCaption) : "I just earned my certificate for completing {$certData['event_name']}! Check out my verified credential here: {$verifyUrl}";

$linkedInShareDesktop = "https://www.linkedin.com/feed/?shareActive=true&text=" . rawurlencode($customCaption);
$linkedInShareMobile = "https://www.linkedin.com/sharing/share-offsite/?url=" . urlencode($verifyUrl);

$basePath = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
if ($basePath === '/') {
    $basePath = '';
}

$branding = org_page_branding($eventOrg, $basePath, __DIR__, true);
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(i18n_get_lang(), ENT_QUOTES | ENT_HTML5, 'UTF-8') ?>" dir="<?= i18n_get_dir() ?>">
<head>
    <link rel="icon" href="<?= htmlspecialchars($branding['logo']) ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= __e('page.success.title') ?> - <?= htmlspecialchars($certData['event_name']) ?> - <?= htmlspecialchars($branding['name']) ?></title>
    <?php i18n_lang_switcher_css(); ?>
    <!-- PDF.js for crisp previews -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap');

        :root {
            --primary-color: #106b9a;
            --primary-hover: #0c567a;
            --secondary-color: #97161b;
            --background: #f4f6f8;
            --card-bg: #ffffff;
            --text-color: #1e293b;
            --border-color: #e2e8f0;
        }

        body {
            margin: 0; padding: 0;
            font-family: 'Inter', sans-serif;
            background-color: var(--background);
            color: var(--text-color);
            display: flex; flex-direction: column; min-height: 100vh;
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

        .container {
            background-color: var(--card-bg);
            padding: 40px;
            border-radius: 12px;
            border: 1px solid var(--border-color);
            box-shadow: 0 4px 12px rgba(0,0,0,0.03);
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
            margin-bottom: 12px;
            font-size: 26px;
            font-weight: 700;
            letter-spacing: -0.02em;
            text-align: center;
        }

        p {
            font-size: 15px;
            color: #64748b;
            line-height: 1.6;
            margin-bottom: 30px;
            text-align: center;
        }

        .btn-primary, .btn-linkedin, .btn-linkedin-outline {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 14px 20px;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            margin-bottom: 20px;
            width: 100%;
            box-sizing: border-box;
            transition: all 0.2s ease;
            border: none;
        }

        .btn-primary {
            background-color: var(--primary-color);
            color: white;
        }
        .btn-primary:hover {
            background-color: var(--primary-hover);
            transform: translateY(-1px);
            box-shadow: 0 4px 6px rgba(16, 107, 154, 0.2);
        }

        .btn-linkedin {
            background-color: #0a66c2;
            color: white;
            margin-bottom: 16px;
        }
        .btn-linkedin:hover { 
            background-color: #004182;
            transform: translateY(-1px);
            box-shadow: 0 4px 6px rgba(10, 102, 194, 0.2);
        }

        .btn-linkedin-outline {
            background-color: transparent;
            color: #0a66c2;
            border: 1.5px solid #0a66c2;
            margin-bottom: 30px;
        }
        .btn-linkedin-outline:hover { 
            background-color: #f3f6f8; 
            transform: translateY(-1px);
        }

        .form-group { margin-bottom: 24px; }
        .form-group label { display: block; margin-bottom: 8px; font-weight: 600; font-size: 14px; color: #475569; }
        .input-group { display: flex; border: 1.5px solid #cbd5e1; border-radius: 8px; overflow: hidden; }
        .input-group input { 
            flex: 1; padding: 14px 16px; border: none; border-right: 1.5px solid #cbd5e1;
            font-family: monospace; background: #f8fafc; color: #0f172a; font-size: 15px; outline: none; box-sizing: border-box;
        }
        .input-group button {
            background: #f1f5f9; border: none; padding: 0 20px; 
            cursor: pointer; font-weight: 600; font-size: 14px; color: #475569; transition: background 0.2s; box-sizing: border-box;
        }
        .input-group button:hover { background: #e2e8f0; color: #0f172a; }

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

    <div class="main-wrapper">
        <div class="container preview-container">
            <div class="preview-box">
                <canvas id="pdf-preview"></canvas>
            </div>
        </div>

        <div class="container">
            <h1><?= __e('page.success.title') ?></h1>
            <p><?= __e('page.success.subtitle') ?></p>

           <a href="download.php?id=<?= htmlspecialchars($certId) ?>" id="downloadBtn" class="btn-primary">
                <svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                <?= __e('page.success.download-btn') ?>
            </a>

            <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 20px 0;">

            <h3 style="margin-top: 0; color: #0f172a; font-size: 18px; font-weight: 700;"><?= __e('page.success.add-profile') ?></h3>
            <p style="font-size: 14px; margin-bottom: 24px; text-align: left;"><?= __e('page.success.add-profile-desc') ?></p>

            <a href="<?= $linkedInAddUrl ?>" target="_blank" class="btn-linkedin">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M4.98 3.5c0 1.381-1.11 2.5-2.48 2.5s-2.48-1.119-2.48-2.5c0-1.38 1.11-2.5 2.48-2.5s2.48 1.12 2.48 2.5zm.02 4.5h-5v16h5v-16zm7.982 0h-4.968v16h4.969v-8.399c0-4.67 6.029-5.052 6.029 0v8.399h4.988v-10.131c0-7.88-8.922-7.593-11.018-3.714v-2.155z"/></svg>
                <?= __e('page.success.add-linkedin') ?>
            </a>

            <a href="<?= $linkedInShareDesktop ?>" target="_blank" class="btn-linkedin-outline" onclick="return handleLinkedInShare(event, '<?= $linkedInShareMobile ?>');">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M4.98 3.5c0 1.381-1.11 2.5-2.48 2.5s-2.48-1.119-2.48-2.5c0-1.38 1.11-2.5 2.48-2.5s2.48 1.12 2.48 2.5zm.02 4.5h-5v16h5v-16zm7.982 0h-4.968v16h4.969v-8.399c0-4.67 6.029-5.052 6.029 0v8.399h4.988v-10.131c0-7.88-8.922-7.593-11.018-3.714v-2.155z"/></svg>
                <?= __e('page.success.post-linkedin') ?>
            </a>

            <div class="form-group" style="margin-top: 20px;">
                <label><?= __e('page.verify.label.cert-id') ?></label>
                <div class="input-group">
                    <input type="text" id="certId" value="<?= htmlspecialchars($certId) ?>" readonly>
                    <button type="button" onclick="copyText('certId', this)" title="Copy Credential ID" style="display:flex; align-items:center; justify-content:center; padding: 0 15px;">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
                    </button>
                </div>
            </div>

            <div class="form-group">
                <label><?= __e('page.success.verify-link') ?></label>
                <div class="input-group">
                    <input type="text" id="verifyUrl" value="<?= htmlspecialchars($verifyUrl) ?>" readonly>
                    <button type="button" onclick="copyText('verifyUrl', this)" title="Copy Verification URL" style="display:flex; align-items:center; justify-content:center; padding: 0 15px;">
                        <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const currentCertId = document.getElementById('certId').value;
            const sentKey = 'dcw_cert_emailed_' + currentCertId;
            if (sessionStorage.getItem(sentKey)) {
                return;
            }

            fetch('send-email.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: 'id=' + encodeURIComponent(currentCertId)
            })
            .then(response => response.json())
            .then(data => {
                if (data.success || data.rate_limited) {
                    sessionStorage.setItem(sentKey, '1');
                    console.log('Automated credential email status: ' + data.message);
                } else {
                    console.warn('Email trigger warning: ' + data.message);
                }
            })
            .catch(error => {
                console.error('Network execution failure during backend handling:', error);
            });
        });

        function handleLinkedInShare(event, mobileUrl) {
            // Check if user is on a mobile device
            if (/Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent)) {
                event.preventDefault();
                // Use the official mobile-supported share endpoint (strips custom text but attaches the preview card reliably)
                window.open(mobileUrl, '_blank');
                return false;
            }
            return true;
        }

        function copyText(inputId, btn) {
            const input = document.getElementById(inputId);
            input.select();
            input.setSelectionRange(0, 99999); 
            document.execCommand("copy");
            
            const originalHTML = btn.innerHTML;
            btn.innerHTML = '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M9 16.2L4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4L9 16.2z"/></svg>';
            setTimeout(() => { btn.innerHTML = originalHTML; }, 2000);
        }

        const pdfUrl = 'download.php?id=<?= htmlspecialchars($certId) ?>&preview=1';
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

    <?= org_footer_html($branding) ?>
</body>
</html>