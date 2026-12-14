# SE Event Registration

WordPress plugin for event registration (technical assignment – Megha).

- Plugin code: `se-event-registration.php`
- Written answers (Tasks 1–4), assumptions and testing steps: [`SUBMISSION.md`](SUBMISSION.md)

## Quick start
1. Copy this folder to `wp-content/plugins/se-event-registration/`
2. Activate the plugin in WordPress admin.
3. Create an `event` post with `event_capacity` and `event_date` custom fields.
4. `POST /wp-json/event-registration/v1/events/{id}/register` while logged in (with `X-WP-Nonce`).
