# Zettelfrei

Anonymous voting for family and friends, no pen and paper required. Originally built for my family's yearly Christmas tree rating on Boxing Day, now usable for any kind of vote: create a room, show the QR code, everyone votes on their phone, and the results are revealed together at the end.

The interface is in German.

## Features

- **Two voting modes per room**
  - *Scores:* 1–10 points per criterion for every entry
  - *Choice:* everyone picks one favourite or up to N
- **Templates when creating a room:** Christmas trees (one entry after another), contest (all entries at once), poll (choice). Each one presets labels, settings, theme and criteria
- **Rating style per room:** string of lights, number buttons, slider or stars with half steps, always stored as 1–10 points
- **Custom labels per room**, e.g. family/families, entry/entries, option/options
- **Room settings:** exclude your own entry, allow photos, one entry at a time or all at once, number of choices
- **Criteria presets by topic** (Christmas tree, food & baking, costumes, decorations, general, overall impression only) plus personal presets per account
- **No account needed to create a room:** the creator is recognised as room admin via cookie and gets a secret admin link for other devices. The link can be regenerated at any time, which invalidates the old one
- **No account needed to join** via link, QR code or 6-character code, just a name
- **Optional accounts:** login only, no public registration. Accounts get personal criteria presets and "Meine Räume" across devices
- **Super admin area** at `/admin`: all rooms with creator, last activity and deletion date; open, delete or keep any room; create, edit and delete accounts; site theme; demo rooms with made-up participants and votes for showing Zettelfrei off
- **Automatic cleanup:** rooms without activity are deleted together with their photos after `ROOM_RETENTION_DAYS` days (default 90), unless marked as kept
- **Anonymous ballots:** a ballot only stores an HMAC of the secret device token and the entry or room, never the participant ID. Votes cannot be traced back to a person, not even in the database
- **Change your vote** while voting is open
- **Photos** can be uploaded by anyone in the room. They are resized to 2000 px in the browser and only visible to room members
- **Reveal** place by place from last to first, or all at once
- **Link previews** (Open Graph) for Discord, WhatsApp and others, while every page is marked `noindex` via meta tag and `X-Robots-Tag` header so search engines don't list it
- **Live status** via polling
- **Themes** Christmas, dark, light: the site theme is set by the super admin, each room has its own theme, and every device can pick a theme that applies everywhere

## Stack

Laravel 13, Blade components, Tailwind CSS 4, Alpine.js, SQLite (MySQL works too via `DB_*`).

## Local setup

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
npm run build
php artisan serve
```

A [Nix flake](./flake.nix) with PHP 8.5 and Node 24 is included if you prefer a dev shell (`nix develop`) instead of installing them yourself.

Create a super admin:

```bash
php artisan user:create you@example.com --name=You --admin
```

Without `--password` a password is generated and printed. Then open `http://localhost:8000` and create a room, no account required. To test with several people, open the room link in a private window or on your phone.

Tests:

```bash
php artisan test
```

## Deployment (Docker)

Every push to `main` runs the tests first, then the GitHub Action builds and pushes `ghcr.io/newtox/zettelfrei:latest`.

1. Generate an app key once:
   ```bash
   docker run --rm --entrypoint php ghcr.io/newtox/zettelfrei artisan key:generate --show
   ```
2. Deploy `docker-compose.yml` (e.g. as a Portainer stack from this repository) and set `APP_KEY`, `APP_URL`, `ADMIN_EMAIL` and `ADMIN_PASSWORD` as environment variables. `PORT` (default 8095) and `DATA_PATH` (default `/docker_volumes/zettelfrei`) are optional. The super admin is created on first start. You can remove the password afterwards, an existing account is never overwritten.
3. Put a reverse proxy in front, e.g. Caddy:
   ```
   vote.example.com {
       reverse_proxy 127.0.0.1:8095
   }
   ```

Database, photos, sessions and logs live in the volume mounted at `/var/www/html/storage`. Migrations run automatically on container start. The scheduler for the cleanup (daily at 04:00) runs in its own `zettelfrei-scheduler` container from the same image.

More accounts can be created in the admin area or inside the container:

```bash
docker exec -it -u www-data zettelfrei php artisan user:create someone@example.com --name=Someone
```

### Environment variables

| Variable | Default | Description |
| --- | --- | --- |
| `APP_KEY` | – | Required. Also used for the anonymous ballot hashes and the encrypted admin links, so never change it once rooms exist |
| `APP_URL` | – | Public URL, used for links and QR codes |
| `DEFAULT_THEME` | `christmas` | Site theme until one is set in the admin area |
| `ROOM_RETENTION_DAYS` | `90` | Days without activity until a room is deleted, `0` disables the cleanup |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | – | Creates a super admin on start if the account does not exist yet |
| `POLL_INTERVAL_MS` | `4000` | How often phones poll for status updates |
| `MAX_PHOTOS_PER_ENTRY` | `3` | Most photos per entry (at least 1) |
| `MAX_PHOTO_KB` | `12288` | Maximum upload size per photo |
| `SESSION_SECURE_COOKIE` | `true` | Cookies only over HTTPS. Set to `false` only if Zettelfrei runs without HTTPS |

## Contributing

Bug reports and ideas are welcome as issues. If you want to change something yourself:

1. Fork the repository
2. Create a branch: `git checkout -b feature/your-feature`
3. Commit your changes: `git commit -m 'Add your feature'`
4. Push the branch: `git push origin feature/your-feature`
5. Open a pull request

How to run it locally is described under [Local setup](#local-setup). For bigger changes, please open an issue first so we can talk about it.

## License

This project is licensed under the **Creative Commons Attribution-NonCommercial-ShareAlike (CC BY-NC-SA)** License.

- **License**: [CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

By contributing, you agree that your contributions will be licensed under the same license.

## Contact

Have questions or found a bug?
- Open an issue on GitHub
- Or reach out to me at [justin.lys26@gmail.com](mailto:justin.lys26@gmail.com)
