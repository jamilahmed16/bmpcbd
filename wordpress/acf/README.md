# ACF: member profiles (সদস্য)

The member post type and its fields live in ACF on bmpc.bd (ACF → Post Types, ACF → Field Groups),
so the council can adjust them in the WordPress admin. These files are the definitions as created:

| File | What |
|---|---|
| `post-type-bmpc_member.json` | Post type `bmpc_member` (admin-only: not public, not searchable, no front-end URLs) |
| `group_bmpc_member.json` | Field group "সদস্যের তথ্য": status, member number, directory switch, admin note, every join-form field |

The behaviour is in the theme, `wordpress/divi/theme-src/inc/members.php`:
each join-form submission creates a profile, approving one assigns `BMPC-<year>-<number>` in Bangla numerals,
ID documents are opened only through WordPress by admins, and `page-members.php` shows approved members
(name, photo, district, বীর মুক্তিযোদ্ধা parent) at `/members/`.

To recreate on another site: ACF → Tools → Import, or the Novamira abilities `acf-create-post-type` and
`acf-create-fieldgroup` with these payloads.
