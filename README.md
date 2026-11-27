# Privacy HQ

Phone-first (portrait) data-protection and cybersecurity simulation. Reach **100% Customer Trust** to finish a level; Level 2 starts with 250 coins and 0% trust.

## Where things live

```
https://datagovernance.africa/privacy-hq/leaderboard.php   <- leaderboard (main folder)
https://datagovernance.africa/privacy-hq/app/              <- the game (web version, "app" subfolder)
```

| Repo path | What it is |
|---|---|
| `www/` | The game (source). Used for the Android app and the GitHub Pages `/app` site |
| `deploy/privacy-hq/` | Ready-to-upload hosting folder: `leaderboard.php`, `data/`, and `app/` (a copy of `www/`) |
| `.github/workflows/android-build.yml` | Builds the Android APK (and an AAB for Google Play) |
| `.github/workflows/pages.yml` | Optional: publishes `www/` to GitHub Pages under `/app/` |

## 1. Upload to your web host

Upload the **contents of `deploy/privacy-hq/`** to the `/privacy-hq/` folder on datagovernance.africa:

- `leaderboard.php`
- `data/` (the `.htaccess` inside blocks web access to the score file; PHP creates `leaderboard.json` itself, so `data/` must be writable by PHP)
- `app/` (the game)

If you edit `www/`, copy it into `deploy/privacy-hq/app/` again before uploading.

## 2. Leaderboard and unique company names

- Company names are unique. "Acme Tech", "acme  tech" and "ACME-TECH" count as the same name.
- When a player taps **Enter Privacy HQ**, the game asks the server to reserve the name. If another player already has it, the start is rejected with "That company name is already taken."
- A name is tied to the phone or browser that claimed it (a private token, stored hashed on the server), so that device can keep playing or replay with it. Clearing app data or reinstalling loses that ownership.
- Starting a game needs an internet connection so the name can be checked.
- The server keeps each company's best run (higher level first, then higher score).
- The leaderboard sends CORS headers, so the Android app (which runs on `https://localhost`) can reach it.
- Scores come from the player's device, so a determined player could fake one. Treat the leaderboard as casual.

## 3. Android app

1. Push this repo to GitHub (branch `main`).
2. Open **Actions → Build Privacy HQ Android App** (or **Run workflow**).
3. When it finishes, download from **Artifacts**: `PrivacyHQ-debug-apk` (install directly on a phone) and `PrivacyHQ-release-aab` (unsigned, for Google Play after signing).

The app is locked to portrait and always opens the headquarters view at 175% zoom.

## Music

The music is generated inside the game (no audio files). It starts after the first tap and can be switched with the **Music** button. It pauses when the app is in the background.
