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

echo "\n=== Results: $passes passed, $fails failed ===\n";
exit($fails > 0 ? 1 : 0);
