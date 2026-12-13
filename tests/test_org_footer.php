<?php
/**
 * Test Suite: organization-scoped public footer
 *
 * DB-free: exercises helpers/org_footer.php, which decides what the footer on
 * the public portal shows for the organization being viewed.
 *
 * Run with: php tests/test_org_footer.php
 */

require_once __DIR__ . '/../helpers/organization.php';
require_once __DIR__ . '/../helpers/org_footer.php';

define('K_PATH_FONTS', __DIR__ . '/../vendor/tecnickcom/tcpdf/fonts/');
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../helpers/i18n.php';

echo "=== Running Organization Footer Tests ===\n\n";
$passes = 0;
$fails = 0;

function assertTest(bool $condition, string $desc): void {
    global $passes, $fails;
    if ($condition) {
        echo "  [PASS] $desc\n";
        $passes++;
    } else {
        echo "  [FAIL] $desc\n";
        $fails++;
    }
}

$defaults = [
    'blurb'         => 'DCW default blurb',
    'generic_blurb' => 'Acme issues certificates here.',
    'socials'       => ['facebook' => 'https://facebook.com/dcw', 'mastodon' => 'https://wikis.world/@dcw'],
    'links'         => [['subscribe', 'https://dcw.example/sub'], ['contact', 'https://dcw.example/contact']],
];

$acme = [
    'id' => 7,
    'slug' => 'acme',
    'bio' => '  Acme is a Wikimedia user group.  ',
    'social_links' => '{"linkedin":"https://linkedin.com/company/acme","github":"https://github.com/acme"}',
    'contact_email' => 'hi@acme.example',
];

echo "Test 1: Another organization never shows the default organization's footer...\n";
$f = org_footer_content($acme, $defaults);
assertTest($f['blurb'] === 'Acme is a Wikimedia user group.', 'uses its own bio, trimmed');
assertTest(array_keys($f['socials']) === ['linkedin', 'github'], 'uses only its own social links');
assertTest(!in_array('https://facebook.com/dcw', $f['socials'], true), 'default social links are not leaked');
assertTest($f['links'] === [['contact', 'mailto:hi@acme.example']], 'only a mailto contact link, no default subscribe/membership');

echo "\nTest 2: An organization with an empty profile gets neutral output, not DCW's...\n";
$bare = ['id' => 8, 'slug' => 'bare', 'bio' => null, 'social_links' => null, 'contact_email' => null];
$f = org_footer_content($bare, $defaults);
assertTest($f['blurb'] === 'Acme issues certificates here.', 'falls back to the generic blurb');
assertTest($f['socials'] === [], 'no social icons');
assertTest($f['links'] === [], 'no links');

echo "\nTest 3: The default organization keeps the deployment defaults...\n";
$dcw = ['id' => 1, 'slug' => 'dcw', 'bio' => null, 'social_links' => null, 'contact_email' => 'x@dcw.example'];
$f = org_footer_content($dcw, $defaults);
assertTest($f['blurb'] === 'DCW default blurb', 'default blurb');
assertTest($f['socials'] === $defaults['socials'], 'default socials when none saved');
assertTest($f['links'] === $defaults['links'], 'default links');
$f = org_footer_content(null, $defaults);
assertTest($f['blurb'] === 'DCW default blurb' && $f['links'] === $defaults['links'], 'no organization in scope counts as default');

echo "\nTest 4: The default organization's own saved profile wins over .env defaults...\n";
$dcw['bio'] = 'Custom DCW bio';
$dcw['social_links'] = '{"x":"https://x.com/dcw"}';
$f = org_footer_content($dcw, $defaults);
assertTest($f['blurb'] === 'Custom DCW bio', 'saved bio overrides default blurb');
assertTest($f['socials'] === ['x' => 'https://x.com/dcw'], 'saved socials override default socials');

echo "\nTest 5: Bad stored values are dropped...\n";
$evil = ['id' => 9, 'bio' => '', 'contact_email' => 'not-an-email',
    'social_links' => '{"linkedin":"javascript:alert(1)","x":"https://x.com/ok"}'];
$f = org_footer_content($evil, $defaults);
assertTest($f['socials'] === ['x' => 'https://x.com/ok'], 'non-http social URL skipped');
assertTest($f['links'] === [], 'invalid contact email skipped');

echo "\nTest 6: Icon rendering...\n";
$html = org_footer_socials_html(['github' => 'https://github.com/a"b', 'unknown' => 'https://e.com', 'x' => 'https://x.com/a']);
assertTest(substr_count($html, '<a ') === 2, 'platforms without an icon are skipped');
assertTest(strpos($html, 'a"b') === false && strpos($html, '&quot;') !== false, 'URL is attribute-escaped');
assertTest(strpos($html, 'rel="noopener"') !== false, 'external links carry rel=noopener');
foreach (ORG_SOCIAL_PLATFORMS as $p) {
    assertTest(org_social_icon_path($p) !== null, "icon exists for supported platform '$p'");
}

echo "\nTest 7: Page branding (name, logo, home link, header links)...\n";
define('ORG_URL_HOME', 'https://default.example/');
define('ORG_URL_ABOUT', 'https://default.example/about');
define('ORG_URL_SUBSCRIBE', 'https://default.example/sub');
define('ORG_URL_CONTACT', 'https://default.example/contact');
define('ORG_URL_POLICY', 'https://default.example/policy');
define('ORG_URL_TWITTER', 'https://x.com/default');
$root = sys_get_temp_dir() . '/org_branding_' . bin2hex(random_bytes(4));
mkdir($root . '/uploads', 0755, true);
file_put_contents($root . '/uploads/logo.png', 'x');

$b = org_page_branding($acme, '/portal', $root);
assertTest($b['name'] !== '', 'has a name');
assertTest(strpos($b['logo'], 'data:image/svg+xml;base64,') === 0 && !$b['has_logo'], 'no uploaded logo gives a neutral placeholder, not the default logo');
assertTest($b['url'] === '/portal/c/acme', 'home link falls back to its own community page');
assertTest($b['nav'] === [], 'no default header links for another organization');
assertTest(strpos(json_encode($b), 'default.example') === false, 'nothing from the deployment defaults leaks in');

$withLogo = $acme + ['logo_path' => 'uploads/logo.png', 'home_url' => 'https://acme.example/', 'about_url' => 'https://acme.example/about'];
$b = org_page_branding($withLogo, '/portal', $root);
assertTest($b['logo'] === '/portal/uploads/logo.png' && $b['has_logo'], 'uploaded logo is used');
assertTest($b['url'] === 'https://acme.example/', 'own home URL is used');
assertTest($b['nav'] === [['about', 'https://acme.example/about']], 'own About link is shown');

$b = org_page_branding($dcw, '', $root);
assertTest($b['logo'] === '/assets/DCW_logo.png' && $b['is_default'], 'default organization keeps the bundled logo');
assertTest($b['url'] === 'https://default.example/', 'default organization keeps ORG_URL_HOME');
assertTest($b['nav'][0] === ['about', 'https://default.example/about'], 'default organization keeps its header links');

$b = org_page_branding($bare, '', $root, true);
assertTest($b['footer']['links'] === [] && $b['footer']['socials'] === [], 'full mode still adds nothing for a bare organization');
$b = org_page_branding(null, '', $root, true);
assertTest(isset($b['footer']['socials']['x']), 'full mode adds X for the default organization');
assertTest(in_array(['policy', 'https://default.example/policy'], $b['footer']['links'], true), 'full mode adds the policy link for the default organization');

$html = org_footer_html(org_page_branding($acme, '', $root));
assertTest(strpos($html, 'Powered by') !== false && strpos($html, 'DCW Certificate Engine') !== false, 'Powered by credit is always present');
assertTest(strpos($html, 'hi@acme.example') !== false && strpos($html, 'default.example') === false, 'footer shows own contact, no default links');
unlink($root . '/uploads/logo.png');
rmdir($root . '/uploads');
rmdir($root);

echo "\nTest 8: Email branding...\n";
$root = sys_get_temp_dir() . '/org_email_' . bin2hex(random_bytes(4));
mkdir($root . '/uploads', 0755, true);
file_put_contents($root . '/uploads/logo.png', 'x');
$e = org_email_branding($acme, 'https://portal.example', $root);
assertTest($e['name'] !== '' && $e['logo_url'] === null, 'another organization without a logo gets no logo, never the default one');
assertTest($e['home_url'] === 'https://portal.example/c/acme', 'home link is its community page');
$e = org_email_branding($withLogo, 'https://portal.example', $root);
assertTest($e['logo_url'] === 'https://portal.example/uploads/logo.png' && $e['home_url'] === 'https://acme.example/', 'own logo and website are used');
$e = org_email_branding($dcw, 'https://portal.example', $root);
assertTest($e['logo_url'] === 'https://portal.example/assets/DCW_logo.png' && $e['home_url'] === 'https://default.example/', 'default organization keeps deployment branding');
$e = org_email_branding(null, 'https://portal.example', $root);
assertTest($e['home_url'] === 'https://default.example/', 'no organization uses deployment branding');
unlink($root . '/uploads/logo.png');
rmdir($root . '/uploads');
rmdir($root);

echo "\n=== Results: $passes passed, $fails failed ===\n";
exit($fails > 0 ? 1 : 0);
