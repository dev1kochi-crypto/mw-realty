# Introduction

Only the endpoints added or changed in the latest updates: AI chat & matching, voice chat, Property Details sections, calculators, cross-border compare, trust engine, listing automation, market demand.

<aside>
    <strong>Base URL</strong>: <code>https://mw.realty.mightywarnersdemo.com/</code>
</aside>

**Only the endpoints added or changed in the latest updates**, filed by feature. Each feature's
introduction explains how its endpoints fit together and lists *connected* endpoints documented
under another feature. Everything else is unchanged — the complete references are
[/docs/frontend](/docs/frontend) (website & customer app) and [/docs/crm](/docs/crm) (CRM).

| Feature | Where |
|---|---|
| 1 & 5 · AI property matching + conversational assistant | **AI chat & property matching** |
| New · Voice chat (speech → text) | **AI chat & property matching** › Voice chat (mic) |
| 2 · Authenticity and trust engine | **Trust engine (CRM)** |
| 3 · Investment intelligence | **Property Details — new sections**, **Calculators** |
| 4 · Cross-border property intelligence | **Cross-border compare** |
| 6 · Agency listing automation | **Listing automation (CRM)** |
| 7 · Demand and market analytics | **Market demand** |
| Other | **Performance insights (CRM)** |

Endpoints under `/api/crm/…` need a CRM token (`POST /api/crm/auth/login`, then
`Authorization: Bearer {token}`); the rest are the public website / app API described below.

## Not in the API yet

| What | Note |
|---|---|
| Recording that a visitor opened the insights section | The website posts to `/track/insight-view` (web route, session cookie) — no `/api` endpoint for the app yet. |
| Calculations | By design there is no calculate endpoint — see **Calculators** for the formulas. |

    The same API the website uses. All responses are JSON. Example responses for `GET` endpoints were recorded from real data, so field names and nesting are exact.

    ## Headers

    Send these on every request:

    | Header | Value | Why |
    |---|---|---|
    | `Accept` | `application/json` | Errors always come back as JSON. |
    | `X-Device-Id` | A random id (16–60 letters, digits or `-`, e.g. a UUID) the app creates on first launch and keeps | Identifies the device for the AI chat, enquiry history and listing stats, in place of the website's cookie. Without it the AI chat cannot continue a conversation and screen views are not recorded. |
    | `Authorization` | `Bearer {token}` | Only when a user is signed in. Required for the **User Account** endpoints; optional elsewhere (enquiries sent with it appear in the user's account). |
    | `User-Agent` | Your app's name/version | Requests without one are treated as bots and not tracked. |

    ## Signing in

    1. **Sign up:** `POST /api/auth/register` → emails a 4-digit code → `POST /api/auth/verify-otp` returns a `token`.
    2. **Sign in:** `POST /api/auth/login` (email + password) or `POST /api/auth/google` (access token from the native Google Sign-In SDK) returns a `token`.
    3. Store the token securely (Keychain / Keystore) and send it as `Authorization: Bearer {token}`. Tokens don't expire; `POST /api/auth/logout` revokes the current one.
    4. A `401` on an authenticated endpoint means the token is no longer valid: clear it and show the sign-in screen.

    ## Language and currency

    * `GET /api/languages` lists the languages (currently `en` and `ar`). Send `?lang={code}` on content endpoints; titles, descriptions and labels come back translated.
    * `GET /api/static-translations?lang={code}` returns the UI copy (button labels etc.).
    * Every price is in **AED**. `GET /api/currencies` returns exchange `rate`s (units per 1 AED) for display conversion.

    ## Response format

    Every response (success and error) has the same shape:

    ```json
    { "success": true, "message": "Leads retrieved successfully.", "data": { } }
    ```

    * `success` — `true` / `false`. `message` — a sentence you can show the user.
    * `data` — the payload: an object, a list, or `null`. **Paginated lists** are `data: { "items": [...], "meta": {...}, "links": {...} }`; request the next page with `?page=N`.
    * **Errors** keep the same keys with `success: false` and `data: null`. A `422` adds `errors`: `{"field": ["message"]}` — show them beside each field.

    | Status | Meaning |
    |---|---|
    | `401` | Missing, invalid or expired token — sign in again |
    | `403` | Not allowed (wrong role, plan, or account not approved) |
    | `404` | Not found |
    | `422` | Validation failed — see `errors` |
    | `429` | Too many requests — wait for the `Retry-After` header |

    ## Rate limits (per IP)

    Sign-in: 5/min per email, 30/min overall · Sign-up: 10/hour · OTP: 8/min · Forms and enquiries: 20/hour · AI chat: 8/min and 150/day · Location autocomplete and map: 120/min.

    ## Forms and reCAPTCHA

    The website protects forms (enquiries, viewings, downloads, contact, newsletter, careers, chat details) with Google reCAPTCHA v3 through the `recaptcha_token` field. **While reCAPTCHA is enabled on the server, these endpoints answer `422` with `errors.recaptcha_token` when the field is missing.** Sign-in, sign-up and the user account endpoints don't use it. How the app will pass this check is still open; agree on it with the backend team before building the forms.

    ## Images and files

    Image fields (`image`, `images`, `avatar_url`, `logo_url` …) are absolute URLs. A brochure or floor plan `download_url` is a signed link valid for 15 minutes and needs no token.

