# Reelas Image Renamer companion API

The service behind Reelas Image Renamer Pro's AI suggestions. It checks a licence, counts credits and asks a vision model for
three file names and an alt text. It does not store images.

Needs Node 24 (runs the TypeScript files directly; no build step, no runtime dependencies).

```
npm install      # dev tools only
npm test         # 35 tests
npm run typecheck
npm start        # uses the fake provider unless a real one is configured
```

## Settings (environment)

See `src/config.ts` for the full list. The main ones: the token signing secret, the licence file (see
`licenses.example.json`), the database path and the vision provider.

## Routes

| Route | What it does |
| --- | --- |
| `POST /v1/auth/activate` | Licence key plus a one-way site fingerprint in, one-hour site token out. |
| `POST /v1/suggest` | Request id, language, mode and a small image in; candidates, alt text and credits left out. |
| `GET /v1/credits` | Balance, monthly allowance, top-up credits and renewal date. |
| `POST /v1/admin/topup` | Adds bought credits (admin key only). |

A repeated `request_id` returns the earlier answer and is not charged. When there are no credits the answer is `402`.

## Not done yet

The Anthropic adapter has not been run against the live service. Choose the production provider and measure cost on
100 real images before launch.
