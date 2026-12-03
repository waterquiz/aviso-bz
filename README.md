# Aviso.bz YouTube Auto-Watch Bot

Automated YouTube task watcher for `https://aviso.bz/tasks-youtube` ready for **Railway.com** deployment.

## Railway Deployment Setup

1. Create a new project on [Railway.com](https://railway.com) -> **Deploy from GitHub repo** -> select `aviso-bz`.
2. Open your service **Variables** tab and add:
   - `AVISO_COOKIE`: Your active browser Cookie string for `aviso.bz` (must include `PHPSESSID=...`)
   - `AVISO_USER_AGENT`: Your browser's `User-Agent` string
   - `AVISO_WAIT_MINUTES` *(optional, default `1`)*: Minutes to wait when 0 tasks are left
3. Railway builds from `Dockerfile` and starts `php aviso_youtube.php --auto` automatically.

## Local Usage

```bash
php aviso_youtube.php
```