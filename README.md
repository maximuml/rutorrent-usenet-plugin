# ruTorrent Usenet plugin

Posts completed torrent data from ruTorrent to Usenet with [Nyuu](https://github.com/animetosho/Nyuu). Supports optional split archives, PAR2 recovery files, server-side NNTP settings, a safe NNTP posting test, and downloading the generated `.nzb` from the completed task window.

## Requirements

- ruTorrent with the `_task` plugin enabled
- PHP with JSON support
- Node.js 24 or another version compatible with `@animetosho/parpar` 0.4.6
- `nyuu` 0.4.2
- `@animetosho/parpar` 0.4.6
- `7z` for split archives, or a user-supplied `rar` binary if RAR volumes are preferred

Example dependency installation:

```sh
npm install -g nyuu@0.4.2 @animetosho/parpar@0.4.6
```

Install `7zip` with the OS package manager. The proprietary `rar` binary is optional and is not required.

## Installation

Clone this repository as the `usenet` plugin directory:

```sh
cd /path/to/rutorrent/plugins
git clone https://github.com/maximuml/rutorrent-usenet-plugin.git usenet
chmod +x usenet/post.sh
```

Restart ruTorrent or reload its plugins if the installation requires it.

## Configuration

Open **Settings → Upload to Usenet** in ruTorrent and enter the NNTP host, port, SSL mode, username, password, connection count, article size, and From header. The password field is write-only: it is never returned to the browser.

By default the generated Nyuu configuration is stored inside the active ruTorrent profile:

- single-user profile: `<rutorrent>/share/settings/usenet/nyuu.json`
- per-user profile: `<rutorrent>/share/users/<username>/settings/usenet/nyuu.json`

The file is written atomically with mode `600`. The PHP process and the rTorrent `_task` executor normally need to run as the same OS user so the posting task can read it. To use another server-side location, create `conf.local.php` beside `conf.php`:

```php
<?php
$nyuuConfig = '/secure/path/outside/webroot/nyuu.json';
```

`nyuu.dist.json` documents the remaining Nyuu options copied into the generated configuration.

## Usage

1. Wait until a torrent is complete.
2. Right-click it and choose **Upload to Usenet...**.
3. Choose the newsgroups, optional split archive, and optional PAR2 settings.
4. Start the task. Multi-file torrents are posted completely: without an archive every file is sent; with an archive all files are packed into the volume set first.
5. When the task finishes, use **Save NZB** in the task window to download the generated `.nzb`.

Use **Test NNTP** before posting. It checks TCP/TLS connectivity and authentication, then checks posting permission without publishing a test article.
