# UEC Backend — Third-Party Integrations

**Audience:** the engineer provisioning credentials and the operations owner.

Every integration:
- reads credentials from the environment only;
- uses a thin client with timeouts, bounded retries on connection errors and 5xx, and a row in `integration_logs` per call (no bodies, no secrets);
- can be checked and live-tested from **Dashboard → Integrations**;
- degrades gracefully: an unconfigured provider is hidden from the app (payments) or skipped (WhatsApp notices, push), and is never reported as working.

| Integration | Status in this delivery | Verified by |
|---|---|---|
| Paystack | Implemented; **awaiting live/test keys** | Automated tests against faked Paystack API (initialize, verify, webhooks, subscriptions, refunds, plan sync) |
| Monnify | Implemented; **awaiting keys** | Automated tests against faked Monnify API (auth, init, query, card-token renewals, webhooks) |
| Resend | **Primary email provider**, implemented as a Laravel mail transport + signed delivery webhook; **awaiting API key, webhook secret + verified domain** | Automated tests of the HTTP payload, failover, webhook signature, delivery status and suppression |
| Zoho ZeptoMail | **Fallback email provider** (used when Resend fails); **awaiting token + verified domain** | Automated test of the HTTP payload and of failover from Resend; local pipeline verified end-to-end with the log mailer |
| WhatsApp Business (Cloud API) | Implemented; **awaiting WABA, phone number ID, token, approved templates** | Automated test of the authentication-template payload |
| Firebase Cloud Messaging v1 | Implemented; **awaiting service account + project** | Automated tests (OAuth JWT grant, per-token send, invalid-token pruning, campaign counts) |
| Google Sign-In | Implemented; **awaiting OAuth client IDs** | Automated tests with locally generated RSA keys and a faked JWKS endpoint |
| Cloudinary | Implemented: avatars + private media (`cloudinary` disk); **awaiting cloud name + key/secret** | Automated tests of upload signatures, authenticated uploads per resource type, expiring download links, signed CDN links, deletes, admin attachment links and the migration command |
| Amazon S3 | Implemented via Laravel's S3 disk; **awaiting bucket + IAM keys** | Disk abstraction tested with fakes; live test on the Integrations page |
| Redis | Configured and **verified locally** (cache, queue, OTP pipeline) | End-to-end registration through the Redis queue |

> No integration has been tested against the live vendor yet: no credentials were provided. Once keys are in place, run each live test on the Integrations page and the sandbox checklist in [FRONTEND_API_INTEGRATION_HANDOFF.md §H](FRONTEND_API_INTEGRATION_HANDOFF.md#h-feature-integration-checklist).

---

## Paystack
1. Dashboard → Settings → API Keys: copy the **secret key** → `PAYSTACK_SECRET_KEY` (test key on staging, live key on production).
2. Settings → API Keys & Webhooks → **Webhook URL**: `https://api.<domain>/api/v1/webhooks/paystack`.
3. (Optional) `PAYSTACK_WEBHOOK_IPS` with Paystack's published IPs for an extra allow-list.
4. **Plans:** Dashboard → Plans → "Paystack" on each plan creates the Paystack plan and stores its code. With a plan code, Paystack runs the renewal schedule (`charge.success` webhooks). Without one, our scheduler charges the saved authorization (`/transaction/charge_authorization`).
5. Events handled: `charge.success`, `subscription.create`, `subscription.disable`, `subscription.not_renew`, `invoice.payment_failed`, `refund.processed` (others are recorded and ignored).
6. **Test:** Integrations → Paystack → Test connection (lists one transaction). Sandbox card: Paystack test card `4084 0840 8408 4081`.

## Monnify
1. Monnify dashboard → Developer: **API key**, **secret key**, **contract code** → `MONNIFY_API_KEY`, `MONNIFY_SECRET_KEY`, `MONNIFY_CONTRACT_CODE`.
2. `MONNIFY_BASE_URL`: `https://sandbox.monnify.com` (staging) / `https://api.monnify.com` (production).
3. Webhook URL: `https://api.<domain>/api/v1/webhooks/monnify` (transaction completion + refund).
4. Checkouts are **card-only**, so the reusable card token can be charged for renewals (`/api/v1/merchant/cards/charge-card-token`). Card tokenization must be enabled on the Monnify contract. **[CONFIRM with Monnify]**
5. Amounts are sent in naira (Monnify API); everything internal stays in kobo.

## Email: Resend (primary) → Zoho ZeptoMail (fallback)
`MAIL_MAILER=failover` sends every email (OTP codes, welcome, password changed, email/phone changed, account deleted, payment receipts, subscription started/renewed/plan changed/renewal failed/cancelled/expired/reactivated) through **Resend**. If Resend rejects the email, cannot be reached or has no key, the same email goes through **ZeptoMail**, and Resend is skipped for the next 60 seconds. The order comes from `MAIL_FAILOVER_MAILERS` (default `resend,zeptomail`). Every attempt is in `integration_logs`. The delivery log (Push notifications → Delivery log) shows which provider sent each email.

### Resend
1. Resend → Domains: add the sending domain (e.g. `domainname.org`) and add the DNS records it shows (SPF, DKIM, bounce MX). `MAIL_FROM_ADDRESS` must be on this domain.
2. Resend → API Keys: create a key with **Sending access** (restricted to that domain) → `RESEND_API_KEY`.
3. Resend → Webhooks → Add endpoint `https://api.<domain>/api/v1/webhooks/resend`. Select `email.delivered`, `email.delivery_delayed`, `email.bounced`, `email.complained`, `email.failed` and `email.suppressed`. Copy the **signing secret** (`whsec_…`) → `RESEND_WEBHOOK_SECRET`.
4. Webhooks are verified (Svix signature, 5-minute replay window), de-duplicated by `svix-id` and processed on the `webhooks` queue (Operations → Webhooks lists them; failed ones can be reprocessed). They:
   - set the delivery status on the matching delivery-log row. A status never goes backwards: a late "delivered" never hides a bounce.
   - add the address to `email_suppressions` on a **permanent** bounce, a spam complaint or a Resend suppression. Transactional notices then skip email for that address. OTP emails are still attempted because the member asked for one, and verifying an email OTP removes the suppression.
5. Keep open/click tracking **off** in Resend (privacy; the app ignores those events).
6. **Test:** Integrations → Resend → Send test email (sends through Resend only).

### Zoho ZeptoMail (fallback)
1. Add and verify the **same** sending domain (SPF, DKIM) in ZeptoMail, so fallback emails are authenticated too.
2. Create a Mail Agent → SMTP/API → copy the **Send Mail token** → `ZEPTOMAIL_TOKEN` (without the `Zoho-enczapikey` prefix).
3. `ZEPTOMAIL_HOST` for your data centre (`api.zeptomail.com`, `.eu`, `.in`); optional `ZEPTOMAIL_BOUNCE_ADDRESS` (configured in ZeptoMail).
4. ZeptoMail delivery events are not consumed. Bounces of fallback emails show only in the ZeptoMail console.
5. **Test:** Integrations → Zoho ZeptoMail → Send test email (sends through ZeptoMail only).

## WhatsApp Business Platform
1. Meta Business → WhatsApp → create the app and add the phone number. Copy the **phone number ID** and **WABA ID**. Create a **system-user permanent token** with `whatsapp_business_messaging`.
2. Create and get approval for an **Authentication** template (copy-code button), e.g. `uec_otp`, language `en`. Set `WHATSAPP_OTP_TEMPLATE`.
3. Optional utility templates for notices, mapped by type in `WHATSAPP_TEMPLATES`, e.g. `password_changed:uec_password_changed,payment_receipt:uec_receipt,subscription_renewal_failed:uec_renewal_failed`. Each template's body variable `{{1}}` receives the member's name or the plan/amount (see `app/Notifications`). Notices without a configured template are sent by email only.
4. SMS fallback for undelivered WhatsApp OTPs is **[CONFIRM J.1 #5]** — no SMS provider has been chosen. In local/testing, an unconfigured WhatsApp skips delivery and logs it; in other environments the job fails loudly so the issue is visible.

## Firebase Cloud Messaging (HTTP v1)
1. Firebase console → Project settings → Service accounts → generate a key (JSON). Save it as `storage/credentials/firebase.json` (gitignored, outside every storage disk and the web root; on a server that is `shared/storage/credentials/firebase.json`, kept across releases) and leave `FIREBASE_CREDENTIALS` empty. Alternatively set `FIREBASE_CREDENTIALS` to another path (relative paths start at the project root), or base64-encode the JSON into `FIREBASE_CREDENTIALS_BASE64`. Set `FIREBASE_PROJECT_ID`. Never put it in `storage/app/public` (served at `/storage`).
2. Register the Android and iOS apps in the same project. Upload the **APNs auth key**. Send `google-services.json` and `GoogleService-Info.plist` to the mobile team (not committed to git).
3. The backend sends to device tokens (registered via `POST /me/devices`). Payload: `notification{title,body}` + `data{route,type}`; Android sound + high priority (plus `channel_id` when `FIREBASE_ANDROID_CHANNEL_ID` is set), APNs sound + priority 10.
4. **Delivery rules** (`app/Integrations/Firebase/FcmClient.php`):
   - A device is removed only when FCM blames the token: `UNREGISTERED`, `SENDER_ID_MISMATCH`, 404, or `INVALID_ARGUMENT` naming `message.token`. An `INVALID_ARGUMENT` about the payload is a plain failure, so a payload bug can never wipe the device table.
   - One retry per send: an expired OAuth token (401) is refreshed; 429/5xx/no response waits for `Retry-After` (capped at 5 s).
   - `THIRD_PARTY_AUTH_ERROR` means the APNs key is missing or wrong in Firebase: iOS sends fail, Android still works.
   - `uec:prune` (daily) removes devices not seen for 270 days (`UEC_PUSH_STALE_DEVICE_DAYS`); the app re-registers on every launch, which refreshes `last_seen_at`.
5. **What sends push:** admin campaigns (Engagement → Push notifications: everyone, platform, app version or chosen users; now or scheduled), the daily devotional and Saturday Sunday School reminders (Engagement → Mobile app, off by default), and subscription started / renewal failed / expired. Payment receipts and account notices are email only.
6. **Test end to end:** sign in to the app on a phone and allow notifications, then Dashboard → Integrations → Firebase: enter that account's email → **Send test push**. It reports how many devices accepted it and removes expired registrations. Leave the email blank to check the credentials only.

## Google Sign-In
1. Google Cloud console → OAuth consent screen → Credentials: create **Web**, **iOS** and **Android** OAuth clients. The Android client needs the SHA-1/SHA-256 of both the upload key and the Play app-signing key.
2. Set `GOOGLE_WEB_CLIENT_ID`, `GOOGLE_IOS_CLIENT_ID` and `GOOGLE_ANDROID_CLIENT_ID`; any of them is accepted as the token audience.
3. Give the mobile team the client IDs and the reversed iOS client ID URL scheme.

## Cloudinary
Cloudinary holds **all media**: avatars (public) and, with `UEC_PRIVATE_DISK=cloudinary`, the private files: hymn audio, solfa scans and feedback attachments.

1. Cloudinary console → Settings → API Keys: `CLOUDINARY_CLOUD_NAME`, `CLOUDINARY_API_KEY`, `CLOUDINARY_API_SECRET`; optional `CLOUDINARY_FOLDER` (default `uec`). Set the **same values on the API and admin hosts** (the dashboard uploads, the API serves links).
2. **Avatars** are uploaded with a signed request and an incoming transformation `c_fill,g_auto,w_512,h_512` (stored already cropped, without original metadata) to `uec/avatars`, and delivered with `f_auto,q_auto`. If Cloudinary cannot be reached, a JPEG/PNG avatar falls back to the server's public disk (HEIC needs Cloudinary).
3. **Private media** (`app/Integrations/Cloudinary/CloudinaryAdapter.php`, the `cloudinary` disk):
   - Stored under `uec/private/…` as delivery type **authenticated**: no URL works without a signature from the backend.
   - Resource type by extension: audio (`mp3`, `m4a`, `aac`, `ogg`, …) → `video` (Cloudinary stores audio as video); images → `image`; PDFs and everything else → `raw`. The disk path `hymns/audio/12-vocal-x1.mp3` becomes the asset `uec/private/hymns/audio/12-vocal-x1` (`video`, format `mp3`).
   - Links, `CLOUDINARY_PRIVATE_DELIVERY`:
     - `download` (default): Cloudinary's download API with `expires_at`; links stop working after `uec.media.signed_url_ttl_minutes` (15). Served from `api.cloudinary.com`, not the CDN. **Check audio seeking on a real iPhone and Android** before launch.
     - `signed`: signed CDN links (`res.cloudinary.com/…/authenticated/s--…--/…`): fast and seekable, but they **never expire**: a shared link keeps working until the file is replaced. Expiring CDN links need Cloudinary's token-based access (premium plans).
   - Replacing or deleting a file deletes the asset and invalidates CDN copies.
   - Free-plan size limits: 10 MB per image or raw file, 100 MB per video/audio file. The app's own limits are 5 MB per feedback file and 50 MB per audio track.
4. **Moving existing files:** `php artisan uec:media:to-cloudinary --from=local` (or `--from=s3`) copies every hymn audio file, solfa scan and feedback attachment to Cloudinary under the same paths. Run it with `--dry-run` first. Originals are not deleted; feedback attachments are re-pointed to Cloudinary, hymn rows need no change.
5. **Test:** Integrations → Cloudinary → Test connection (credentials), then Operations → Health: "Private storage (cloudinary)" uploads, reads back and deletes a small file. Then play a hymn track in the dashboard's hymn editor.

## Amazon S3 (alternative to Cloudinary for private media)
1. Create a **private** bucket (block all public access), versioning on, default encryption (SSE-S3), and a lifecycle rule that expires `healthchecks/` after 1 day.
2. Create an IAM user or role limited to that bucket: `s3:GetObject`, `s3:PutObject`, `s3:DeleteObject`, `s3:ListBucket`.
3. Set `UEC_PRIVATE_DISK=s3` and the `AWS_*` variables. Hymn audio, solfa scans and feedback attachments then live in S3 and are served through ~15-minute signed URLs.
4. (Optional) CloudFront in front of the bucket with signed URLs.

## Redis
- Used for cache (catalogue, bundles, Bible chapters, settings), queues (`otp`, `webhooks`, `notifications`, `default`), admin sessions, OTP challenges, rate limiters and scheduler locks.
- Production: Redis 7 with `appendonly yes` (AOF persistence) so pending OTPs and queued jobs survive restarts; `maxmemory-policy noeviction` for the queue/session database.

## Bible text
KJV is public domain; other versions need a licence (**[CONFIRM J.1 #6]**). Import on the API host:
```bash
php artisan uec:bible:import KJV /path/to/kjv.json --name="King James Version" --licence="Public domain"
```
Accepted formats: JSON rows `{"book":"GEN","chapter":1,"verse":1,"text":"…"}`, the common 66-book nested JSON layout (`[{ "chapters": [["v1","v2"],…] }, …]` in canonical order), or CSV `book,chapter,verse,text`. Rows are validated (USFM book, chapter range, non-empty text) before anything is written, and the import is idempotent (upsert). Then enable or hide versions under **Dashboard → Bible**.
