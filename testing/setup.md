## Web and Device Setup

The PHP application in `html/` stores users, lanterns, and their settings in MySQL. The firmware in `main.py` identifies each device by its Wi-Fi MAC address and checks in with `html/lantern_checkin.php`. The endpoint returns settings for an active registered lantern, records its firmware version and check-in time, and delivers a queued firmware update once.

### Web deployment

1. Create a MySQL database and database user with your hosting provider. Note the database hostname, database name, username, and password.
2. Copy `wind_lantern_db_config.example.php` to `wind_lantern_db_config.php` one directory above the public `html/` directory, then enter the database values. Keep the completed file out of source control and outside the public web directory.
3. Import `html/schema.sql` into the new database using the provider's database tools or a MySQL client.
   For an existing installation, apply unapplied SQL migration files in `html/migrations/` in filename order. The constraint-reconciliation migration removes the stale `lanterns_chk_5` temperature check and restores the flicker-intensity check; confirm generated constraint names with `SHOW CREATE TABLE lanterns` if the schema was customized.
   Apply `20261207_fast_update_mode.sql` before deploying the new PHP files, then deploy the updated firmware including `fast_update.py`. Older firmware continues normal check-ins but cannot enter fast mode or acknowledge settings.
4. Visit `/windlantern/admin.php` and create the first administrator account while the `users` table is empty. After setup, the page requires an administrator login.
5. In the administration page, register each lantern's MAC address, initial address, owner username, and owner password. Use the device's station/Wi-Fi MAC address. Email addresses are optional and can be added or edited for any user in the administration page.
6. Sign in to `/windlantern/index.php` to edit the lantern settings. The dashboard settings endpoint should be `https://windlantern.wabitronics.com/lantern_checkin.php` unless your deployment uses a different host.

### Device setup

1. Install MicroPython on the Pico W and copy the current firmware files from the repository to its filesystem. `main.py` is the startup module.
2. Create `secrets.py` from `secrets-example.py` and set the Wi-Fi network name and password. Do not commit the completed secrets file.
3. On startup, the firmware loads `config.json`, connects to Wi-Fi, and checks in with the configured settings endpoint. If the device has not been configured for Wi-Fi, hold the setup button low on GP16 during startup to launch the `WindLantern-Setup-<last-four-MAC>` access point. The portal is open and remains available for up to ten minutes.
	Select a nearby network from the list, or select Other network and enter its name for a hidden or unlisted network. The list contains up to 20 networks found when setup started, ordered by signal strength.
	After selecting Connect, the page shows connection progress. Once the network settings are saved, the lantern lights turn green and the page offers Done; the lantern restarts after Done or after 20 seconds. If the phone loses the setup connection, the green lights indicate success.
4. Register the device's MAC address in the admin page. The first successful check-in receives its address and settings; the firmware periodically checks again based on `settings_update_interval`.
5. To request a firmware update, queue it for the lantern in the admin page. The next check-in claims the one-time request, and the device pulls the firmware repository and restarts.

At startup, `main.py` compares `/ugit_candidate.py` with `/ugit.py`. If the candidate exists and differs, it copies the candidate through `/lib/ugit_next.tmp`, checks the copy, saves the previous updater as `/lib/ugit_previous.py`, and installs the copy as `/ugit.py` before importing it. The candidate stays in place. If installation is interrupted after the old updater is moved, the next startup restores it; if the installed updater fails to import, startup attempts to restore the previous one. `/lib` is ignored by ugit, so the recovery files survive normal sync.

The old updater downloads `main.py` and `ugit_candidate.py` as ordinary firmware files, but ignores `/ugit.py`. Keep the candidate in the firmware repository until all intended devices have received it; after removing it from the repository, a subsequent firmware update deletes the device copy. A stale candidate remains authoritative until then and can overwrite a separately updated `ugit.py`. To prepare a new candidate, copy the desired updater into `ugit_candidate.py`. Run `python3 -m unittest testing.test_ugit -v` to check the current candidate matches this project's updater.

The first rollout still uses the old updater and is not protected against partial downloads. Comparing the candidate and copy does not establish that the candidate is complete or correct; a damaged but importable candidate can replace a working updater. Test on an accessible device first, starting with the original `ugit.py`, and confirm `Installed ugit candidate` on restart. Test a missing candidate and an invalid candidate too. A bad candidate may be retried on each startup until it is removed or replaced; recovery depends on an intact previous updater and writable flash.

The candidate updater stages changed files in `/.ugit-stage` and checks their sizes and Git blob hashes before installing them. A failed download does not install files or request a reset. Installation is not atomic across files, so power loss or a write error during installation can still leave a partial update; the backup is for manual recovery and does not restore all file types. Staging needs space for all changed files in addition to the backup. If an interruption leaves `/.ugit-stage` behind, later candidate updates stop before replacing the backup or staging directory: after checking the device state, remove that staging directory and its contents manually before retrying.

Existing devices keep the endpoint in their own `config.json`; updating the database or firmware default does not change it. Update that file on devices still using the old endpoint if they cannot reach it to receive the new setting.

The check-in endpoint is public to the device and does not require a dashboard login. It accepts fast-mode activations and settings acknowledgments based only on the matching active MAC address; these can be spoofed by someone who knows that address. The older `wind_lantern_settings.json` settings path is not used by the current firmware.