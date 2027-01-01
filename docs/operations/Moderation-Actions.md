# Moderation actions

A moderator resolves a content report with one of five actions. All of them go through `App\Moderation\ReportProcessor::resolveReport()`, which also resolves every other pending report on the same content, notifies the reporters, invalidates their trust scores and writes a `content_moderation_action` audit row.

| Action                | Admin queue button                    | Content                                                                                               | Owner                                                                    | Reports  | Audit action                                        |
| --------------------- | ------------------------------------- | ----------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------ | -------- | --------------------------------------------------- |
| `accept`              | Hide + ban owner                      | hidden                                                                                                | banned (profile hidden, all content hidden), `admin_hidden` notification | accepted | `admin_confirmed`, plus `admin_banned` on the owner |
| `hide_warn`           | Hide + warn                           | hidden; a reported **user** is not banned, their `about` and `currently_working_on` texts are cleared | warning notification, not banned                                         | accepted | `admin_hide_warned` (user: `admin_warned`)          |
| `warn`                | Warn                                  | unchanged (a hidden item or banned user stays hidden)                                                 | warning notification, not banned                                         | accepted | `admin_warned`                                      |
| `reject`              | Reject                                | restored, unless an admin had hidden it (`accept`, `hide_warn`) or banned the user                    | untouched; a ban stays                                                   | rejected | `admin_reversed`, or `report_rejected` if it stays  |
| `reject_not_for_kids` | Reject + not for kids (projects only) | as `reject`, and the project's `not_for_kids` is set to 2 (moderator: the owner can't lift it)        | untouched, no notification (as when an admin edits `not_for_kids`)       | rejected | as `reject`, plus `admin_not_for_kids`              |

Use `hide_warn` for a first offense (for example suggestive content by a child) and `accept` for clear abuse.

Hidden content with an accepted report, and everything of a banned account, is deleted 14 days later unless it is appealed or held as evidence: see [Retention](./Content-Moderation.md#retention-hidden-content-is-deleted-after-14-days).

The warning is a `ModerationNotification` with `moderation_action = 'admin_warning'` (`'admin_hide_warning'` for `hide_warn` on hidden content). Its text is the moderator's message; when the message is empty, the notifications API shows the translated default `catro-notifications.moderation-warning.message`. For `admin_hide_warning`, while the content is hidden, the API appends that it will be deleted 14 days after it was hidden (`catro-notifications.moderation-warning.deletion`).

**Admin notifications.** The notifications admins get about content to review (`auto_hidden`, `review_requested`, `brigading_suspected`) carry `review_url` in the notifications API: the moderation queue filtered to exactly that content (`/admin/moderation/report/list?filter[content_id][type]=3&filter[content_id][value]=<id>`), and the notifications page opens it instead of the content. Owners get `auto_hidden` too, so the link is only added when the recipient has `ROLE_ADMIN`.

**Reasons.** Every owner notification that announces a hide or a warning (automatic flags, community hides, `accept`, `hide_warn`, `warn`) carries `moderation_reason` (JSON, `ModerationNotification::reason()`): the report category, the names of flagged images (look file names without the hash prefix, or that the screenshot was flagged) and the text fields a signal was found in. The notifications API appends it translated (`catro-notifications.moderation-reason.*`): the flagged images and fields when there are any, otherwise a kid-friendly sentence for the category. Scores and detector details are never shown. `accept` notifies the owner too (`admin_hidden`, default text `catro-notifications.moderation-hidden.message`, plus the deletion sentence while the content is hidden). `flagAgeSignal()` takes the texts as named arguments (`name:`, `description:`, `credits:`), so it knows the field.

**Appeal results.** The appellant's notification stores an English message (also what the data export holds), and in `moderation_reason` the content's name, the moderator's note and whether the content stays hidden. The notifications API builds the message from these in the reader's language (`catro-notifications.appeal-result.*`); results stored without them stay English.

## Where the actions are available

- Admin moderation queue (`/admin/moderation/report/list`): the warn buttons share an optional message field.
- The report's **Show** page (`/admin/moderation/report/{id}/show`) has the same buttons, then the reported content: what an automatic flag found comes first, outlined in red (flagged images with their NSFW score, the texts containing a flagged signal), then a project's other images, sounds and texts, as on Approve Projects (other content types: only the flags and a link to the content). The flags come from `content_report.flagged_assets`; reports from before it are read from their note (`image "<file>" has NSFW score …`, `adults-only signal "…"`).
- `reject_not_for_kids` is only offered in the admin queue and on the Show page, not by the API or the console.
- API: `PUT /api/moderation/reports/{id}/resolve` with `{"action": "hide_warn", "message": "..."}` (admin only).
- Console, for scripted moderation (never close reports with raw SQL, it skips notifications, audit and trust caches):

```bash
bin/console catro:moderation:resolve <content_type> <content_id> <accept|reject|hide_warn|warn> --admin=<admin username> [--message="..."]
```

`content_type` is `project`, `user`, `studio` or `comment`. The command resolves all pending reports on that content and records the resolution for the given admin.
