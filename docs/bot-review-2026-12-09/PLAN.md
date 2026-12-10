# Bot rating & review ("Ulasan Bot") — implementation plan

Client request (9 Dec 2026): after an applicant finishes using the chatbot, the bot asks them (optionally) to rate and
review the service. Applicants who already reviewed are never asked again, and the prompt must not feel like spam
(roughly once every 3-4 sessions). The feature is summarised on the main dashboard and managed on its own page.

## Decisions (confirmed with the user)

| Topic | Decision |
| --- | --- |
| When a session "ends" | (1) an officer who replied to the applicant resolves the service ticket with a closing message; (2) a bot session that served the applicant goes idle for `BOT_SESSION_TIMEOUT` (30) minutes |
| Frequency | every 3rd ended session per WhatsApp number (Admin can change 1-20) |
| Skip / ignore | offered again N sessions later; only a given rating stops future prompts |
| Access | Admin: view + settings + delete. Pimpinan: view only. Petugas: dashboard card only |
| Scale | 1-5 stars (digits, "4 bintang", "nilai 4", or ⭐ emoji) + optional free-text comment |
| Engine | Opsi B (`BOT_ENGINE=laravel`) only; Opsi A replies come from BalesOtomatis AI |

## Design

- **Data**: `bot_reviews` (conversation, number, ticket, trigger, status, rating, comment, session_no, prompted/expires/rated/completed timestamps);
  `conversations.review_sessions` (ended-session counter) and `conversations.review_counted_at` (last counted session marker).
- **Status**: `Menunggu` (asked) → `Dinilai` (rated, waiting for comment) → `Selesai`; `Menunggu` → `Dilewati` (0) / `Diabaikan` (other message or expired).
- **Served session**: `session_state.served` is set when a menu answer / AI answer is shown, a complaint is submitted, or a complaint status is checked;
  it survives returning to the main menu within the same session.
  Sessions with an abandoned complaint draft or in the officer queue are not counted.
- **Triggers**:
  - `TicketQueueService::resolve()` (closing message sent, an officer replied: `first_response_at`) → `BotReviewService::sessionEnded(..., 'ticket')`.
    Tickets closed without any officer reply, or converted to a complaint, are not counted.
  - No prompt while the applicant is in the middle of a form (complaint draft, passport status lookup); a pending prompt never
    captures form input (it is closed as ignored).
  - Idle sessions are re-checked under a row lock (`last_inbound_at` unchanged), so a message arriving while maintenance runs keeps the session open.
  - `kancil:pemeliharaan` (every 5 minutes) → `closeIdleSessions()` for bot conversations idle ≥ timeout and ≤ `BOT_REVIEW_IDLE_MAX_HOURS` (no backlog after downtime);
    `expireStale()` closes unanswered prompts.
- **Bot**: `BotEngine::route()` first checks a pending prompt. A rating/skip/comment is answered and starts a fresh session;
  any other message closes the prompt and continues through the normal menu flow (the bot never forces an answer).
- **Settings**: `bot_settings` keys `review_enabled`, `review_every_sessions`, `review_window_hours` (defaults from `config/kancil.php` → `review`).
- **Response rate** = rated / prompts no longer waiting for a rating (open prompts are left out).
- **Dashboard**: "Ulasan Pengguna Bot" card (average, distribution, response rate, latest 3 comments, link for Admin/Pimpinan).
- **Ulasan Bot page** (`/ulasan`): statistics, distribution, settings form, filterable/paginated list (rating, status, date range, search), delete.

## Test matrix

| Level | File | Covers |
| --- | --- | --- |
| Unit | `tests/Unit/BotReviewParsingTest.php` | rating parser (valid/invalid inputs), served-session rule, prompt texts |
| Feature | `tests/Feature/BotReviewFlowTest.php` | served flag, rating → comment, emoji, skip, ignore, 88/media/ADU during prompt, expiry, truncation, other conversation |
| Feature | `tests/Feature/BotReviewTriggerTest.php` | every-N on resolved tickets, dashboard endpoints, never again after rating (also other conversation with same number), re-offer after skip, no duplicate pending, settings (N, window, disabled), Opsi A, idle sessions (count once, not served, still active, backfill guard, draft, waiting officer, no double count with ticket), expiry by maintenance, WhatsApp webhook pipeline, simulation command |
| Feature | `tests/Feature/UlasanPageTest.php` | role access (page, settings, delete, sidebar), list/filters/validation/pagination, XSS escaping, statistics, settings save/validation/clamping, delete, dashboard card per role |
| Feature | `tests/Feature/FaqIntegrationTest.php`, `CommandsTest.php` | migration rollback/re-apply, maintenance output |
| E2E | `tests/e2e/ulasan-bot.spec.js` | dashboard card → page, statistics, pagination, filters, settings + server validation, real flow (resolve 3rd-session ticket in Antrean → prompt in chat → answer via bot engine → listed), delete with confirm, Pimpinan read-only, Petugas 403 |
