# White-Labeling and Onboarding Guide

This portal can carry more than one brand. There are two ways to use it, and they are set
up differently:

| | **A. Join an existing portal** | **B. Run your own install (fork)** |
|---|---|---|
| For | A community that wants certificates without hosting anything | A chapter or institution that wants its own domain, database and mail |
| Who does the work | A super admin of that portal, then your own admin | You |
| Where branding lives | The database, edited in the admin panel | `.env`, `i18n/en.json` and `assets/` on your server |
| Code changes needed | None | None |

Read the section that matches you, then the shared reference at the end.

---

## How branding is split

Every public page shows branding from one of two places. Knowing which is which explains
nearly every "why does it still say DCW?" question.

**Per organization (database).** Edited by an organization admin under **Organization** in
the admin panel. Each organization has its own:

| Setting | Shown on |
|---|---|
| Name | Page title, header, copyright line, emails |
| Logo | Header, footer, browser tab, admin panel, emails. Without one, a letter badge is shown (emails show the name instead) |
| Website | Brand link on public pages and in emails |
| About page | "About" link in the header |
| Mission statement (bio) | Footer description |
| Social links (LinkedIn, X, Facebook, Instagram, YouTube, GitHub) | Footer icons |
| Contact email | "Contact" link in the footer |
| Cover banner, Meta-Wiki, Telegram, X links | Community hub page (`/c/<slug>`) |

**Per deployment (`.env` and `i18n/en.json`).** One value for the whole install. These
describe the **default organization**, which is organization ID 1 and the portal at `/`:

`ORG_NAME`, all `ORG_URL_*` links, `site.name` and `footer.blurb` in `i18n/en.json`, and
the fallback logo `assets/DCW_logo.png`.

**The rule:** an organization other than ID 1 never shows the deployment values on its
footer or header links. Its header brand links to its own community page, and the
"About" and "Programs" links are hidden. If it has not filled in a field, that part is left out (or shown
neutrally), not filled with the default organization's text.

"Powered by DCW Certificate Engine" in the footer is the same for everyone. It credits the
open-source project and should stay.

---

## A. Join an existing portal (onboarding)

### Super admin: add the organization

1. Sign in and open **Organizations**.
2. Enter the organization's name and the email address of its lead, then create it.
   The portal creates the organization and emails the lead an invitation. The link works
   for 48 hours; use **Resend invite** if it expires.
3. Tell the lead what to fill in (next section). Until they do, the community page works
   but is bare: no logo, no description, no social icons.

### Organization admin: complete the profile

1. Open the invitation email and choose a password.
2. Open **Organization** and fill in, in this order:
   1. **Logo.** PNG, JPEG or WebP, up to 2 MB. SVG is refused on purpose.
   2. **Name, slug and certificate code.** The slug is the web address (`/c/<slug>`). The
      certificate code prefixes certificate IDs (for example `WMSP`). Choose both now;
      changing them later breaks links you have already shared.
   3. **Contact email.** Shown as the footer's "Contact" link.
   4. **Social links.** Full `https://` URLs. Leave a platform empty to hide its icon.
   5. **Mission statement.** Up to 500 characters. It becomes the footer description.
   6. **Website** and **About page**, if you have them. The website becomes the link on your
      name and logo; without it that link goes to your community page.
   7. **Cover banner** and the Meta-Wiki, Telegram and X links, if you have them.
3. Open your community page at `/c/<slug>` in a private window and check the header,
   footer, logo and links. Everything you see should be yours.
4. Create your first event and a test participant, and open the certificate link, before
   announcing anything.

### Onboarding checklist

- [ ] Organization created, lead invited
- [ ] Invitation accepted, password set
- [ ] Logo uploaded
- [ ] Name, slug and certificate code final
- [ ] Contact email set
- [ ] Mission statement written
- [ ] Social links added
- [ ] `/c/<slug>` checked in a private window
- [ ] Test event issued and its certificate opened

---

## B. Run your own install (fork)

### 1. Get the code and dependencies

```bash
git clone https://github.com/<you>/dcw-certificate-portal.git
cd dcw-certificate-portal
composer install
```

### 2. Database

Create an empty MySQL or MariaDB database and import `database.sql`. This creates the
tables, a default super admin, and **organization ID 1** named "Deoband Community
Wikimedia". Rename it to your organization in step 5.

### 3. Configuration

```bash
cp config.example.php config.php
cp .env.example .env
```

Fill in `.env`. The settings that describe **your** organization:

```env
# Public address of this install (no trailing slash). Required in production.
PORTAL_BASE_URL="https://certificates.example.org"

ORG_NAME="Wikimedia España"

# Core links
ORG_URL_HOME="https://wikimedia.es/"
ORG_URL_ABOUT="https://wikimedia.es/Acerca"
ORG_URL_PROGRAMS="https://wikimedia.es/Programas"
ORG_URL_PARTNERSHIPS="https://wikimedia.es/Socios"
ORG_URL_NEWS="https://wikimedia.es/Noticias"
ORG_URL_VISION="https://wikimedia.es/Vision"

# Footer links
ORG_URL_SUBSCRIBE="https://wikimedia.es/Suscribir"
ORG_URL_MEMBERSHIP="https://wikimedia.es/Membresia"
ORG_URL_POLICY="https://wikimedia.es/Politica"
ORG_URL_CONTACT="https://wikimedia.es/Contacto"
ORG_EMAIL_MODERATOR="moderator@wikimedia.es"

# Social links
ORG_URL_MASTODON="https://mastodon.social/@yourorg"
ORG_URL_FACEBOOK="https://facebook.com/yourorg"
ORG_URL_INSTAGRAM="https://instagram.com/yourorg"
ORG_URL_LINKEDIN="https://linkedin.com/company/yourorg"
ORG_URL_TWITTER="https://twitter.com/yourorg"
ORG_URL_YOUTUBE="https://youtube.com/@yourorg"
```

The same file holds the database login (`DB_*`), mail (`SMTP_*`), and
`SUPER_ADMIN_PASSCODE`. See `.env.example`.

> Keep your own links in `.env`, never in PHP files. Then `git pull` from upstream does
> not conflict with your changes.

### 4. Name, footer text and logo

**Text.** Edit `i18n/en.json`:

```json
"site.name": "Wikimedia España",
"footer.blurb": "Wikimedia España is an independent local chapter of the Wikimedia Foundation..."
```

Other languages fall back to English for any key they do not translate. If you ship a
translated bundle, update `footer.blurb` and `site.name` there too, or visitors who use
that language will still read the original organization's text.

**Logo.** Replace `assets/DCW_logo.png` with your own, keeping the file name. This is the
fallback used whenever an organization has no uploaded logo, so it is what your root
portal shows until you upload one in the admin panel.

### 5. Make organization ID 1 yours

Sign in at `/admin/login.php` (default `admin` / `password123`, **change it immediately**
under **Manage Users**), open **Organization** and set organization 1's name, logo,
contact email, social links and mission statement. Anything you fill in here takes
priority over the `.env` defaults on the public footer. Anything you leave empty falls
back to `.env`.

### 6. Default language

To change the language new visitors see, add your bundle (see
[i18n/README.md](i18n/README.md)), then in `helpers/i18n.php` set:

```php
define('I18N_DEFAULT_LANG', 'es');
```

### 7. Permissions and production

Make `uploads/` writable (`chmod -R 755 uploads/`). Block public access to `.env`,
`config.php` and `vendor/` as described in the README's **Production Security** section.

### 8. Launch checklist

- [ ] `composer install` done, `.env` and `config.php` created
- [ ] `database.sql` imported
- [ ] Default `admin` password changed, `SUPER_ADMIN_PASSCODE` changed
- [ ] `PORTAL_BASE_URL` set
- [ ] `ORG_*` values and `i18n/en.json` describe your organization, not DCW
- [ ] `assets/DCW_logo.png` replaced
- [ ] Organization 1 profile filled in
- [ ] Test email sent from the admin panel
- [ ] Test event issued; certificate downloaded and verified

---

## Reference

### Where is the default organization's name used?

`ORG_NAME` and `site.name` are used where no single organization is in scope, such as the
sender name on system emails and pages that are not tied to an organization.

### What is always platform-level

- **"Powered by DCW Certificate Engine"** in the footer, for every organization.
- **The admin invitation email** that tells a new community lead to join. It comes from
  the portal operator, so it uses the deployment name and logo (`ORG_NAME`, `ORG_URL_HOME`).
- **Admin login, password-reset and invitation pages**, which appear before the portal
  knows which organization the person belongs to.
- **The preview image shared when a certificate link fails to render**, which falls back to
  the deployment logo.
- **Super admins** see the deployment logo in the admin panel, since they work across all
  organizations.

Organization admins see their own organization's logo in the admin panel. Emails about a
certificate (availability, claim and OTP, certificate delivery) use the organization that
issued it. A password-reset email uses the admin's own organization.

### Subscribe and Become a member

These two footer links exist only for the default organization, where they come from
`ORG_URL_SUBSCRIBE` and `ORG_URL_MEMBERSHIP`. Other organizations show a Contact link
built from their contact email, and use the mission statement and social links to point
people elsewhere.

### "It still says DCW" troubleshooting

| What you see | Cause | Fix |
|---|---|---|
| Wrong description in the footer | Mission statement empty | Fill in the mission statement under **Organization**. A fork should also edit `footer.blurb` |
| Wrong or missing social icons | No social links saved | Add them under **Organization** |
| No Subscribe or Membership links | Intended: only the default organization has them | Only the contact link is shown for other organizations |
| No "About" link in the header | About page not filled in | Add it under **Organization**. "Programs", "News" and the like only exist for the default organization |
| A letter in a blue circle instead of a logo | No logo uploaded (intended, so another organization never shows DCW's) | Upload one under **Organization** |
| DCW name in an invitation email | Invitations come from the portal operator | Expected, see "What is always platform-level" |
| Old text after editing `en.json` | A translated bundle is being served | Update that language's bundle as well |
