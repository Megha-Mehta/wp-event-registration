# WordPress Developer Assignment – Event Registration System

**Candidate:** Megha
**Tools used:** Claude (AI assistant, via claude.ai chat) for help with planning, drafting the plugin code and written answers; WordPress developer documentation (REST API, `$wpdb`, `dbDelta`) for reference. I used AI as a helper, and I went through the code to understand the locking approach, the unique key, and why a custom table was chosen.
**Approx. time spent:** 2 hours

---

## Assumptions

1. The `event` CPT and the `event_capacity` / `event_date` custom fields already exist (the plugin registers them only if missing, for local testing).
2. Empty or `0` capacity means **unlimited**.
3. `event_date` is stored as `Y-m-d`. Registration closes after that date.
4. Only **published** events accept registrations.
5. Any logged-in user (any role) may register.
6. MySQL/MariaDB with InnoDB (the WordPress default) is used, which row locks and transactions require.

---

## Task 1 – Requirement Analysis & Technical Planning

### 1. Questions to clarify with the client
- Which user roles can register? Do guests ever need to (e.g. register then create an account)?
- Is `event_capacity` ever empty or 0? Does that mean unlimited?
- Can the capacity be edited after people have registered (e.g. lowered below the current count)?
- Does registration close at a deadline, at the event start, or at the end of the event date? Which timezone?
- Are events paid or free? (Payments change the design a lot.)
- Can users cancel? Is there a waiting list? (Both come later in Task 4, so it is better to design for them now.)
- What should the confirmation email contain? Do admins also need notification?
- Does the admin need export (CSV), search, or manual add/remove of attendees?
- Expected traffic: a few registrations per day, or a spike when a popular event opens? (Matters for concurrency.)
- Privacy: how long do we keep registration data? Is GDPR export/erase required?

### 2. How to store registrations
**Choice: custom database table** (`wp_event_registrations`: `id, event_id, user_id, status, created_at`).

| Option | Verdict |
|---|---|
| Post meta (array of user IDs on the event) | Simple but weak. The array is read, changed and written back as a whole, so concurrent requests overwrite each other (lost updates). No unique constraint, no efficient "events for this user" query, can't be indexed, and it grows into a big serialized blob. |
| One post meta row per registration (`add_post_meta`, non-unique) | Better, but still no real uniqueness guarantee, and queries/counts go through the slow, generic `postmeta` table. |
| Custom post type `registration` | Gives free admin UI, but heavy (one `wp_posts` row plus meta per registration) and still no unique constraint. |
| **Custom table** | A `UNIQUE (event_id, user_id)` index enforces no duplicates at DB level, `COUNT(*)` is fast with an index, supports transactions, and has a `status` column ready for waiting list/cancellation. |

The trade-off is that I must create and migrate the table myself (`dbDelta` on activation) and build the admin list manually. That is acceptable for the integrity guarantees.

### 3. Preventing duplicate registrations
Two layers:
1. **Application check** inside the transaction (`SELECT ... WHERE event_id AND user_id`) for a friendly error message (409).
2. **Database `UNIQUE KEY (event_id, user_id)`**, which is the real guarantee even if two requests slip past the check at the same moment.

### 4. Ensuring capacity is not exceeded
Inside a transaction, lock the event row, count confirmed registrations, compare to `event_capacity`, then insert. Only after the insert succeeds do we commit. The count and insert happen while the lock is held, so no one else can slip in between.

### 5. Two users, one last seat
Without protection: both requests read `count = capacity - 1`, both pass the check, both insert, and the event is **over-booked** (classic race condition / TOCTOU).

With my approach: request A takes the row lock (`SELECT ... FOR UPDATE` on the event's `wp_posts` row). Request B blocks on that same statement. A inserts and commits. B then gets the lock, counts again, sees the event is full and is rejected with "event is full". Exactly one user gets the seat.

(Alternatives: `GET_LOCK()` named locks, or a `seats_taken` counter updated with `UPDATE ... SET seats_taken = seats_taken + 1 WHERE seats_taken < capacity` and checking affected rows.)

### 6. Where to put the code
**A custom plugin.** Registration is business logic and data, not presentation. If it lived in the theme, switching or updating the theme would silently remove the feature and the data tables' logic. A plugin is portable, can be activated/deactivated, versioned, and tested independently. The theme only renders the button/form and calls the API. A `ser_user_registered` action hook lets other code (email, CRM) react without editing the plugin.

---

## Task 2 – Debugging & Code Review

```php
add_action('wp_ajax_register_for_event', 'register_for_event');
function register_for_event() {
    $user_id  = $_POST['user_id'];
    $event_id = $_POST['event_id'];
    update_post_meta($event_id, 'registered_users', $user_id);
    wp_send_json_success();
}
```

### 1 & 2. Problems and what can go wrong

| # | Problem | What could go wrong |
|---|---|---|
| 1 | **No nonce / CSRF check** (`check_ajax_referer`) | A malicious site can make a logged-in user's browser silently register them for events. |
| 2 | **`user_id` taken from `$_POST`** | Any logged-in user can register *anyone else* (or spam-register all users). Must use `get_current_user_id()`. |
| 3 | **No sanitization/validation** of `$_POST` values (also undefined index notices if missing) | Strings, arrays or negative numbers pass through; PHP warnings/notices; unexpected data in the database. Should use `absint( wp_unslash( ... ) )`. |
| 4 | **Event is not validated** | `$event_id` could be a page, post, attachment, trashed/draft event or non-existent ID. `update_post_meta` would happily write meta onto any post, including unrelated content. |
| 5 | **`update_post_meta` overwrites** `registered_users` with a single ID | Every new registration **replaces** the previous one, so only the last user is stored. Data loss and the core feature is broken. |
| 6 | **No duplicate check** | Same user can register repeatedly (if storage were an array, multiple entries). |
| 7 | **No capacity check** | Event can be over-booked without limit. |
| 8 | **Race condition** | Even if checks were added naively (read array, modify, write), two simultaneous requests overwrite each other (lost update) or both pass the capacity check. |
| 9 | **Storage design** (single meta value) | Cannot query "which events did user X join", can't enforce uniqueness, doesn't scale, awkward to extend with cancel/waitlist. |
| 10 | **Not logged-in users:** only `wp_ajax_` (not `_nopriv_`) is hooked, so guests get `0`/400. That's accidentally okay, but there's no explicit capability/login check or helpful error | Misleading behaviour; no clear message. If someone later adds `_nopriv_`, anyone could call it. |
| 11 | **`wp_send_json_success()` always returns success** with no message or error handling, and the function does not `wp_die()`/return after errors | Frontend shows success even when nothing was saved (e.g. `update_post_meta` returns false). Users think they are registered. |
| 12 | No event date / status check | Users can register for past or unpublished events. |
| 13 | No i18n, no error logging, no hook for email | Hard to maintain and extend (email requirement can't be met). |

### 3. Investigating/debugging on a live site
1. **Reproduce safely**: copy the live DB and code to staging; don't experiment in production.
2. **Check logs**: enable `WP_DEBUG_LOG` (with `WP_DEBUG_DISPLAY` false) on staging, or read the server's PHP error log on live, for notices like "Undefined index".
3. **Inspect network calls** in browser DevTools (request payload, response status, response body).
4. **Inspect data**: query `wp_postmeta` for `meta_key = 'registered_users'` and see what is actually stored (one ID per event confirms the overwrite bug); compare to what users report.
5. **Use Query Monitor** to see the queries and hooks that run.
6. **Check access logs** for repeated calls with differing `user_id` values (possible abuse).
7. **Add temporary logging** (`error_log`) around the handler, then remove it.
8. After fixing, **migrate/repair** existing bad data (events with only the last registrant) and communicate with the client.

### 4. Improved implementation
- Verify the nonce (or use REST with `X-WP-Nonce` and a `permission_callback`).
- Require `is_user_logged_in()`; use `get_current_user_id()`, never a client-supplied user ID.
- Validate/sanitize: `absint( wp_unslash( $_POST['event_id'] ) )`.
- Validate event: exists, `post_type === 'event'`, `publish`, not past.
- Store registrations in a custom table with a unique key.
- Transaction + row lock around capacity check and insert.
- Return real errors with correct HTTP codes (401, 404, 409, 400, 500) and descriptive messages.
- Fire `do_action( 'ser_user_registered', ... )` so the confirmation email is sent without coupling.

All of this is implemented in Task 3.

---

## Task 3 – Practical Implementation

**Files:** `se-event-registration.php` (a single-file plugin)

### Why REST API (rather than admin-ajax)
- It is the modern, recommended WordPress approach. It has a clean, resource-style URL (`POST /wp-json/event-registration/v1/events/{id}/register`).
- It has a built-in `permission_callback` and argument validation/sanitization (`args`), which keep auth, validation and logic separated.
- Core verifies the cookie-auth nonce (`X-WP-Nonce`) automatically.
- Returns proper HTTP status codes and `WP_Error` JSON, which are easy for any frontend (or a future mobile app) to consume.

### Requirements checklist
| Requirement | Where |
|---|---|
| Only logged-in users | `permission_callback` (401) + `get_current_user_id()` |
| Accepts event ID | URL param `id`, validated and `absint`'d |
| Event exists and is an `event` | `get_post()`, `post_type`, `post_status` check (404) |
| No duplicates | In-transaction check (409) plus `UNIQUE KEY` |
| Capacity | In-transaction count vs `event_capacity` (409 "full") |
| Register current user | `ser_register_user_for_event()` inserts a row |
| Success/error response | `WP_REST_Response` (201) / `WP_Error` |

### Setup on a local server
1. Install **LocalWP** (easiest) or XAMPP/WAMP/MAMP and create a WordPress site.
2. Copy the `se-event-registration` folder into `wp-content/plugins/`.
3. Activate it in **Plugins**. This creates the `wp_event_registrations` table.
4. Create an **Event** (the CPT appears in the admin menu). In the *Custom Fields* panel (enable it under Screen Options if hidden), add `event_capacity` = `2` and `event_date` = a future date (`YYYY-MM-DD`). Publish.
5. Create 2–3 test users (Users → Add New) to test capacity and duplicates.

### Testing
Log in to the site, open any front-end page, open the browser console, and run (replace `123` with the event ID):

```js
fetch('/wp-json/event-registration/v1/events/123/register', {
  method: 'POST',
  credentials: 'same-origin',
  headers: { 'X-WP-Nonce': wpApiSettings.nonce }
}).then(r => r.json()).then(console.log);
```

If `wpApiSettings` is undefined on your page, add this temporarily to your theme's `functions.php`:
```php
add_action( 'wp_enqueue_scripts', function () { wp_enqueue_script( 'wp-api' ); } );
```

| Scenario | Expected |
|---|---|
| Not logged in | 401 `ser_not_logged_in` |
| Invalid / non-event ID | 404 `ser_invalid_event` |
| First registration | 201, `seats_left` decreases |
| Same user again | 409 `ser_already_registered` |
| Capacity reached (user 3 of 2) | 409 `ser_event_full` |
| Past event date | 400 `ser_event_past` |

The admin sees registered users in the **Registered Users** box on the event's edit screen.

**Optional concurrency test:** in the console, fire several requests at once with different users (or use `ab`/`wrk` with different cookies) against an event with 1 seat; only one should succeed.

### Not included (per assignment)
Frontend form, styling, confirmation email. The email can be added by hooking `ser_user_registered`:
```php
add_action( 'ser_user_registered', function ( $event_id, $user_id ) {
    $user = get_userdata( $user_id );
    wp_mail( $user->user_email, 'Registration confirmed',
        'You are registered for: ' . get_the_title( $event_id ) );
}, 10, 2 );
```

---

## Task 4 – Handling Changing Requirements

### 1. Changes to the data structure
Very little, because the `status` column was designed for this:
- `status` values: `confirmed`, `waitlisted`, `cancelled`.
- Add `waitlist_position`, or simply order waitlisted rows by `created_at` / `id` (first in, first out), which avoids renumbering when someone leaves.
- Add `cancelled_at` (nullable) and optionally `promoted_at` for auditing.
- Change the unique key logic: a user may have only one *active* row per event. Easiest is to keep `UNIQUE (event_id, user_id)` and **reuse the row** (set status back to `confirmed`/`waitlisted` if they re-register after cancelling) instead of inserting a new one.

### 2. Waitlist → confirmed
On cancellation, inside **one transaction with the event row locked**:
1. Set the cancelling user's row to `cancelled`.
2. Select the oldest `waitlisted` row (`ORDER BY id ASC LIMIT 1 FOR UPDATE`).
3. If one exists, set it to `confirmed` and record `promoted_at`.
4. Commit, then fire `do_action( 'ser_waitlist_promoted', ... )` to email that user.

Decision for the client: promote **automatically** (simple, fair) or send an offer with a time limit (e.g. "claim within 24h" via WP-Cron, then move to the next person). I would start with automatic promotion.

### 3. Multiple users claiming the same seat
- Automatic promotion happens server-side in the same locked transaction, so users don't "claim" competitively. The seat goes to the first person in the queue, deterministically.
- A new user registering at the same moment also needs the event lock, so either they wait until the promotion finishes (and see the event as full, so they join the waitlist) or they run first and take the seat, but the waitlist promotion logic must run **before** new registrations are allowed to take free seats. I would enforce this rule: *if anyone is waitlisted, new registrants go to the waitlist*, preserving fairness.
- If the "claim within 24h" model is used, the claim is an atomic `UPDATE ... SET status='confirmed' WHERE id=%d AND status='offered'` and checking `rows_affected === 1`, so only one claim wins.

### 4. Would the original implementation need significant changes?
**No.** Because of the decisions made up front:
- Custom table with a `status` column means no migration is needed beyond adding optional columns.
- Locking logic is already centralised in `ser_register_user_for_event()`. The waitlist is a small branch: where it currently returns "event full", it instead inserts a `waitlisted` row (or the client may want a separate `/waitlist` endpoint).
- Cancellation is a new `DELETE`/`POST .../cancel` route with the same permission and validation patterns.
- The confirmed-count query already filters `status = 'confirmed'`, so cancelled and waitlisted rows don't consume seats.
- Had I used a single post-meta array, I would have had to redesign storage and rewrite the logic, which is why I chose the table.

---

## Limitations of my solution

- Locking uses `SELECT ... FOR UPDATE`, which needs InnoDB. At very high traffic, a counter column or a queue could scale better.
- The confirmation email is not implemented (only the `ser_user_registered` hook is provided).
- Cancellation, waiting list and CSV export are not built (discussed in Task 4).
- Event date/timezone handling is basic.
- Capacity empty/0 is treated as unlimited, which is an assumption.
- The plugin registers an `event` CPT only if missing, which is meant for local testing; on the real site the existing CPT is used.
