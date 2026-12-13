<?php
/**
 * Public-page footer content, scoped to one organization.
 *
 * The footer used to read only the deployment-wide ORG_URL_* constants and the
 * footer.blurb translation, so every community on the portal showed the
 * default organization's description, social icons and links. These helpers
 * pick the viewed organization's own values and only fall back to the
 * deployment defaults for the default organization (id 1).
 *
 * Depends on helpers/organization.php (org_decode_social_links, org_is_http_url).
 * No session, no database, so it can be unit tested on its own.
 */

if (!function_exists('org_is_default')) {
    /** The default organization is the one the deployment's .env describes (id 1). No organization in scope counts as default. */
    function org_is_default(?array $org): bool {
        return $org === null || (int)($org['id'] ?? 0) === 1;
    }
}

if (!function_exists('org_footer_content')) {
    /**
     * @param array|null $org      Row from organizations, or null when none is in scope.
     * @param array      $defaults Deployment defaults:
     *                             'blurb'         footer text for the default organization,
     *                             'generic_blurb' footer text for an organization without a bio,
     *                             'socials'       ['platform' => url] shown for the default organization,
     *                             'links'         [['contact', url], ...] shown for the default organization.
     * @return array{blurb: string, socials: array<string,string>, links: array<int,array{0:string,1:string}>}
     *         'links' entries are [i18n suffix of footer.link.*, url].
     */
    function org_footer_content(?array $org, array $defaults): array {
        $isDefault = org_is_default($org);

        $bio = trim((string)($org['bio'] ?? ''));
        $blurb = $bio !== '' ? $bio : (string)($isDefault ? ($defaults['blurb'] ?? '') : ($defaults['generic_blurb'] ?? ''));

        $socials = [];
        foreach (org_decode_social_links($org['social_links'] ?? null) as $platform => $url) {
            if (org_is_http_url($url)) {
                $socials[$platform] = $url;
            }
        }
        if (!$socials && $isDefault) {
            $socials = $defaults['socials'] ?? [];
        }

        $links = [];
        if ($isDefault) {
            $links = $defaults['links'] ?? [];
        } else {
            $email = trim((string)($org['contact_email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $links[] = ['contact', 'mailto:' . $email];
            }
        }

        return ['blurb' => $blurb, 'socials' => $socials, 'links' => $links];
    }
}

if (!function_exists('org_social_icon_path')) {
    /** SVG path (24x24 viewBox) for a social platform, or null when we have no icon for it. */
    function org_social_icon_path(string $platform): ?string {
        static $paths = [
            'mastodon'  => 'M23.268 5.313c-.35-2.578-2.617-4.61-5.304-4.96C14.94.003 12 .003 12 .003s-2.94 0-5.964.35C3.352.703 1.085 2.735.736 5.313.382 7.912.35 10.825.35 12c0 1.175.032 4.088.386 6.687.35 2.578 2.617 4.61 5.304 4.96 3.023.35 5.96.35 5.96.35s2.937 0 5.96-.35c2.687-.35 4.954-2.735 5.304-4.96.354-2.6.386-5.512.386-6.687 0-1.175-.032-4.088-.386-6.687zM17.42 16.295h-2.316v-6.398c0-1.298-.553-1.956-1.656-1.956-1.22 0-1.83.79-1.83 2.37v3.473H9.3v-3.473c0-1.58-.61-2.37-1.83-2.37-1.103 0-1.656.658-1.656 1.956v6.398H3.502v-6.398c0-2.368 1.517-3.565 3.966-3.565 1.442 0 2.54.55 3.25 1.626L12 9.548l1.282-1.616c.71-1.077 1.808-1.626 3.25-1.626 2.45 0 3.966 1.197 3.966 3.565v6.398z',
            'facebook'  => 'M22 12c0-5.52-4.48-10-10-10S2 6.48 2 12c0 4.84 3.44 8.87 8 9.8V15H8v-3h2V9.5C10 7.57 11.57 6 13.5 6H16v3h-2c-.55 0-1 .45-1 1v2h3v3h-3v6.95c4.56-.93 8-4.96 8-9.75z',
            'instagram' => 'M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zM12 0C8.741 0 8.333.014 7.053.072 2.695.272.273 2.69.073 7.051.014 8.333 0 8.741 0 12c0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98C8.333 23.986 8.741 24 12 24c3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98C15.668.014 15.259 0 12 0zm0 5.838a6.162 6.162 0 100 12.324 6.162 6.162 0 000-12.324zM12 16a4 4 0 110-8 4 4 0 010 8zm6.406-11.845a1.44 1.44 0 100 2.881 1.44 1.44 0 000-2.881z',
            'linkedin'  => 'M19 0h-14c-2.761 0-5 2.239-5 5v14c0 2.761 2.239 5 5 5h14c2.762 0 5-2.239 5-5v-14c0-2.761-2.238-5-5-5zm-11 19h-3v-11h3v11zm-1.5-12.268c-.966 0-1.75-.779-1.75-1.75s.784-1.75 1.75-1.75 1.75.779 1.75 1.75-.784 1.75-1.75 1.75zm13.5 12.268h-3v-5.604c0-3.368-4-3.113-4 0v5.604h-3v-11h3v1.765c1.396-2.586 7-2.777 7 2.476v6.759z',
            'x'         => 'M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z',
            'youtube'   => 'M23.498 6.163a3.003 3.003 0 00-2.11-2.11C19.517 3.545 12 3.545 12 3.545s-7.516 0-9.387.507a3.003 3.003 0 00-2.11 2.11C0 8.033 0 12 0 12s0 3.967.502 5.837a3.003 3.003 0 002.11 2.11c1.871.507 9.387.507 9.387.507s7.517 0 9.387-.507a3.003 3.003 0 002.11-2.11C24 15.967 24 12 24 12s0-3.967-.502-5.837zM9.545 15.568V8.432L15.818 12l-6.273 3.568z',
            'github'    => 'M12 .297c-6.63 0-12 5.373-12 12 0 5.303 3.438 9.8 8.205 11.385.6.113.82-.258.82-.577 0-.285-.01-1.04-.015-2.04-3.338.724-4.042-1.61-4.042-1.61C4.422 18.07 3.633 17.7 3.633 17.7c-1.087-.744.084-.729.084-.729 1.205.084 1.838 1.236 1.838 1.236 1.07 1.835 2.809 1.305 3.495.998.108-.776.417-1.305.76-1.605-2.665-.3-5.466-1.332-5.466-5.93 0-1.31.465-2.38 1.235-3.22-.135-.303-.54-1.523.105-3.176 0 0 1.005-.322 3.3 1.23.96-.267 1.98-.399 3-.405 1.02.006 2.04.138 3 .405 2.28-1.552 3.285-1.23 3.285-1.23.645 1.653.24 2.873.12 3.176.765.84 1.23 1.91 1.23 3.22 0 4.61-2.805 5.625-5.475 5.92.42.36.81 1.096.81 2.22 0 1.606-.015 2.896-.015 3.286 0 .315.21.69.825.57C20.565 22.092 24 17.592 24 12.297c0-6.627-5.373-12-12-12',
        ];
        return $paths[$platform] ?? null;
    }
}

if (!function_exists('org_social_label')) {
    /** Display name for a social platform, used in the icon's tooltip. */
    function org_social_label(string $platform): string {
        static $labels = [
            'mastodon' => 'Mastodon', 'facebook' => 'Facebook', 'instagram' => 'Instagram',
            'linkedin' => 'LinkedIn', 'x' => 'X', 'youtube' => 'YouTube', 'github' => 'GitHub',
        ];
        return $labels[$platform] ?? ucfirst($platform);
    }
}

if (!function_exists('org_footer_socials_html')) {
    /** Render the footer's icon links. Platforms without an icon are skipped. */
    function org_footer_socials_html(array $socials): string {
        $html = '';
        foreach ($socials as $platform => $url) {
            $path = org_social_icon_path((string)$platform);
            if ($path === null) {
                continue;
            }
            $label = htmlspecialchars(org_social_label((string)$platform), ENT_QUOTES, 'UTF-8');
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" title="' . $label . '" aria-label="' . $label . '">'
                . '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="' . $path . '"/></svg></a>' . "\n";
        }
        return $html;
    }
}

if (!function_exists('org_placeholder_logo')) {
    /** Neutral stand-in logo (first letter on a round badge) as a data URI, for an organization that has not uploaded one. */
    function org_placeholder_logo(string $name): string {
        $first = mb_strtoupper(mb_substr(trim($name), 0, 1)) ?: '?';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><circle cx="32" cy="32" r="32" fill="#106b9a"/>'
            . '<text x="32" y="32" text-anchor="middle" dominant-baseline="central" font-family="Arial,Helvetica,sans-serif" font-size="32" font-weight="700" fill="#fff">'
            . htmlspecialchars($first, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}

if (!function_exists('org_page_branding')) {
    /**
     * Everything a public page needs to brand itself for one organization:
     * name, logo, home link, header links and footer content.
     *
     * The default organization (id 1, or none in scope) keeps the deployment
     * values from .env / i18n. Any other organization gets only its own data;
     * missing pieces are left out, never filled with the default's.
     *
     * @param array|null $org      Row from organizations, or null.
     * @param string     $basePath URL path the portal is served from ('' at the root).
     * @param string     $rootDir  Filesystem path of the portal root, to check logo files.
     * @param bool       $full     Also include the X/YouTube icons and policy link
     *                             (the verify and success pages show these; the home page does not).
     * @return array{name:string, logo:string, has_logo:bool, url:string, is_default:bool,
     *               nav:array<int,array{0:string,1:string}>, footer:array}
     */
    function org_page_branding(?array $org, string $basePath, string $rootDir, bool $full = false): array {
        $isDefault = org_is_default($org);
        $name = !empty($org['name']) ? (string)$org['name'] : __('site.name');

        $hasLogo = !empty($org['logo_path']) && is_file(rtrim($rootDir, '/\\') . '/' . $org['logo_path']);
        if ($hasLogo) {
            $logo = $basePath . '/' . $org['logo_path'];
        } elseif ($isDefault) {
            $logo = $basePath . '/assets/DCW_logo.png';
        } else {
            $logo = org_placeholder_logo($name);
        }

        if (!empty($org['home_url']) && org_is_http_url((string)$org['home_url'])) {
            $url = (string)$org['home_url'];
        } elseif ($isDefault || empty($org['slug'])) {
            $url = defined('ORG_URL_HOME') ? ORG_URL_HOME : '';
        } else {
            $url = $basePath . '/c/' . rawurlencode((string)$org['slug']);
        }

        $nav = [];
        if ($isDefault) {
            foreach (['about' => 'ORG_URL_ABOUT', 'programs' => 'ORG_URL_PROGRAMS', 'partnerships' => 'ORG_URL_PARTNERSHIPS',
                      'news' => 'ORG_URL_NEWS', 'vision' => 'ORG_URL_VISION'] as $key => $const) {
                if (defined($const)) {
                    $nav[] = [$key, constant($const)];
                }
            }
        } elseif (!empty($org['about_url']) && org_is_http_url((string)$org['about_url'])) {
            $nav[] = ['about', (string)$org['about_url']];
        }

        $socials = [];
        foreach (['mastodon' => 'ORG_URL_MASTODON', 'facebook' => 'ORG_URL_FACEBOOK', 'instagram' => 'ORG_URL_INSTAGRAM',
                  'linkedin' => 'ORG_URL_LINKEDIN'] + ($full ? ['x' => 'ORG_URL_TWITTER', 'youtube' => 'ORG_URL_YOUTUBE'] : []) as $platform => $const) {
            if (defined($const)) {
                $socials[$platform] = constant($const);
            }
        }
        $links = [];
        foreach (['subscribe' => 'ORG_URL_SUBSCRIBE', 'membership' => 'ORG_URL_MEMBERSHIP'] + ($full ? ['policy' => 'ORG_URL_POLICY'] : []) + ['contact' => 'ORG_URL_CONTACT'] as $key => $const) {
            if (defined($const)) {
                $links[] = [$key, constant($const)];
            }
        }

        return [
            'name' => $name,
            'logo' => $logo,
            'has_logo' => $hasLogo,
            'url' => $url,
            'is_default' => $isDefault,
            'nav' => $nav,
            'footer' => org_footer_content($org, [
                'blurb' => __('footer.blurb'),
                'generic_blurb' => __('footer.blurb-generic', ['org' => $name]),
                'socials' => $socials,
                'links' => $links,
            ]),
        ];
    }
}

if (!function_exists('org_nav_html')) {
    /** Header links for a branding array. Each label comes from the nav.<key> translation. */
    function org_nav_html(array $branding): string {
        $html = '';
        foreach ($branding['nav'] as [$key, $url]) {
            $html .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . __e('nav.' . $key) . '</a>' . "\n";
        }
        return $html;
    }
}

if (!function_exists('org_footer_html')) {
    /** The whole public-page footer for a branding array. "Powered by" is the same for every organization. */
    function org_footer_html(array $b): string {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $f = $b['footer'];

        $links = '';
        foreach ($f['links'] as [$key, $url]) {
            $links .= '<a href="' . $e($url) . '" target="_blank" rel="noopener">' . __e('footer.link.' . $key) . '</a>';
        }

        return '<footer class="site-footer"><div class="footer-container">'
            . '<div class="footer-brand"><img src="' . $e($b['logo']) . '" alt="" class="footer-logo">'
            . '<div class="footer-blurb">' . $e($f['blurb']) . '</div></div>'
            . '<div class="footer-middle"><div class="footer-socials">' . org_footer_socials_html($f['socials']) . '</div>'
            . '<div class="footer-links">' . $links . '</div></div>'
            . '<div class="footer-bottom">&copy; ' . date('Y') . ' <a href="' . $e($b['url']) . '" target="_blank" rel="noopener">' . $e($b['name']) . '</a>. All Rights Reserved.<br>'
            . '<span style="font-size: 12px; opacity: 0.7; display: block; margin-top: 8px;">Powered by '
            . '<a href="https://github.com/Deoband-Community-Wikimedia/dcw-certificate-portal" target="_blank" rel="noopener" style="color: inherit; text-decoration: underline;">DCW Certificate Engine</a></span>'
            . '</div></div></footer>';
    }
}

if (!function_exists('org_admin_logo')) {
    /**
     * Logo for the admin panel header and tab icon, as a path relative to /admin.
     * A super admin sees the deployment logo; an organization admin sees their
     * own organization's logo, or a neutral letter badge if it has none.
     */
    function org_admin_logo(PDO $pdo): string {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $default = '../assets/DCW_logo.png';
        if (is_super_admin()) {
            return $cache = $default;
        }
        $org = get_organization($pdo, get_current_tenant_id());
        if (!$org) {
            return $cache = $default;
        }
        if (!empty($org['logo_path']) && is_file(dirname(__DIR__) . '/' . $org['logo_path'])) {
            return $cache = '../' . $org['logo_path'];
        }
        return $cache = org_placeholder_logo((string)$org['name']);
    }
}

if (!function_exists('org_email_branding')) {
    /**
     * Name, logo and home link for an email sent on behalf of one organization.
     * Email clients cannot show the placeholder badge, so 'logo_url' is null
     * when the organization has no real logo (the template then prints its name).
     *
     * @return array{name:string, logo_url:?string, home_url:string}
     */
    function org_email_branding(?array $org, string $portalUrl, string $rootDir): array {
        $isDefault = org_is_default($org);
        $name = !empty($org['name']) ? (string)$org['name'] : (defined('ORG_NAME') && ORG_NAME !== '' ? ORG_NAME : __('site.name'));

        if (!empty($org['logo_path']) && is_file(rtrim($rootDir, '/\\') . '/' . $org['logo_path'])) {
            $logo = $portalUrl . '/' . $org['logo_path'];
        } else {
            $logo = $isDefault ? $portalUrl . '/assets/DCW_logo.png' : null;
        }

        if (!empty($org['home_url']) && org_is_http_url((string)$org['home_url'])) {
            $home = (string)$org['home_url'];
        } elseif ($isDefault || empty($org['slug'])) {
            $home = defined('ORG_URL_HOME') ? ORG_URL_HOME : $portalUrl;
        } else {
            $home = $portalUrl . '/c/' . rawurlencode((string)$org['slug']);
        }

        return ['name' => $name, 'logo_url' => $logo, 'home_url' => $home];
    }
}
