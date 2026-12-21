# Wind Lantern

A Wi-Fi-connected lantern whose LED flicker responds to local wind conditions. The firmware runs on a Raspberry Pi Pico W using MicroPython. This project is part of [Wabi-Sabi Electronics](https://wabitronics.com).

![wind lantern](wind_lantern.png)

## Architecture

- `main.py` starts the firmware, reads local settings, connects to Wi-Fi, and runs the weather/settings update loop alongside the candle-light thread.
- `nature_api.py` provides Wi-Fi setup, location lookup, time synchronization, and weather requests. Wind speed and gust data come from Open-Meteo.
- `weather_service.py` fetches current wind readings and normalizes timestamps and speed units for the firmware.
- `clock_service.py` coordinates NTP synchronization and the cached lantern-local timezone offset used by night mode.
- `night_mode.py` persists the last day/night mode across reboots.
- `runtime_schedule.py` tracks settings, periodic-work, and time-sync deadlines using MicroPython tick semantics.
- `fast_update.py` tracks fast polling and persists a pending local activation across reboots.
- `lantern_auth.py` provisions and rotates the device key; `secure_http.py` verifies HTTPS for enrollment and check-ins.
- `wind_manager.py` contains the wind/gust simulation shared by firmware and the hardware simulator.
- `lantern_hardware.py` owns the LED pin mapping, PWM setup, and Wi-Fi setup-button input.
- `lantern_config.py` defines firmware defaults and normalizes settings from local configuration and the server.
- `settings_store.py` loads and saves normalized settings in `config.json`.
- `settings_state.py` owns the normalized runtime settings and applies partial updates.
- `html/` contains the PHP dashboard and MySQL schema. The dashboard manages lantern accounts and settings.
- `html/settings_schema.php` defines dashboard metadata and the typed settings payload returned to firmware.
- `html/settings_actions.php` validates settings submissions and persists them after the dashboard checks login and CSRF.
- `html/admin_actions.php` handles administrator account, lantern registration, user update, and firmware-queue actions.
- `html/wind_data.php` fetches geocoding and current weather data for the dashboard's wind/map view.
- `html/lantern_checkin.php` authenticates active lantern check-ins, with a temporary exception for migrated legacy devices. `html/lantern_key.php` handles enrollment.

The settings flow is:

1. Firmware defaults are defined in `lantern_config.py`.
2. At startup, the device loads and normalizes `config.json`.
3. The device periodically checks in with the configured settings endpoint. Valid remote values update the local settings; invalid or missing values keep their current fallback.
4. The resulting settings are saved to `config.json` when they change.

If the server cannot be reached, the device continues using its local settings. The firmware also refreshes weather data periodically and uses the configured address to resolve its location and timezone.

During normal operation, click the setup button to request one immediate settings update; the lantern shows green for 500 ms. Hold the button for five seconds to request fast update mode; the lantern shows green for 2.5 seconds, then contacts the server and checks settings every five seconds for two hours. In fast mode, a click shows green for 200 ms, while another five-second hold requests a return to regular mode and shows blue for 2.5 seconds. If the server is unreachable, mode requests are saved and retried; the two hours begin when the server accepts activation. Holding the button during startup still opens Wi-Fi setup.

The active expiry is saved locally as well as on the server, so fast polling resumes after a reboot even if the server is temporarily unreachable. If neither time synchronization nor a retained clock is available after a reboot, the lantern uses the last known remaining duration until it can synchronize; its local timeout may then run late. The server still expires the mode at the original time.

The dashboard switch can also enable or disable fast mode. Remote activation expires two hours after it is switched on, even if the lantern has not yet checked in. The dashboard and admin page estimate the next check-in from the last recorded settings request and the interval selected by the server for that request, not from an actual device deadline or confirmation that the response arrived. After fast mode expires or is disabled, an overdue fast check-in may instead be followed by regular polling; the regular-interval time is shown as a possibility, not a guarantee. A disconnected lantern may not enter fast mode before it expires. Disable takes effect on the next check-in. Change `FAST_UPDATE_INTERVAL_MS` in `fast_update.py` and `FAST_UPDATE_DURATION_SECONDS` in `html/fast_update.php` to adjust the polling interval and duration.

Select the unit next to either wind reading to display both wind speed and gusts in mph, kph, knots, or m/s. The preference is saved in the current browser and does not change lantern behavior.

Slider adjustments save automatically after a short pause; a centered spinner appears until saving completes. Errors remain visible with a retry option. Other fields still require **Update Settings**, and endpoint and default-setting confirmations remain in place. Auto-save does not make the lantern check in sooner unless fast update mode is active. In fast mode, changes to the current day or night brightness take effect without a fade once received.

Dashboard settings changes are recorded in private daily logs rather than emailed individually. A scheduled job emails each completed Eastern calendar day's log at 9 a.m. Eastern; see [web deployment](testing/setup.md#web-deployment) for setup.

The dashboard shows **Waiting for Lantern**, **Applied**, **Failed**, **Check-in overdue**, or **Check-in unknown** for the latest saved settings. Applied means the lantern reported that it applied and saved that revision; outside fast mode, brightness can still take 15 seconds to fade. An overdue check-in is estimated with a 60-second allowance and does not prove the lantern is offline. The status does not confirm that a physical light or weather service is working. Devices running older firmware cannot acknowledge revisions.

New lanterns require a key. The migration temporarily allows only existing lanterns to check in using their MAC address until their first key is confirmed. The admin page warns of a possible key problem when a denied request for an enrolled lantern has a missing or incorrect key; this can be spoofed, so verify the device before resetting enrollment. An administrator can reset enrollment to revoke a key and permit a replacement. Enrollment uses only the MAC address, so anyone who knows it can claim the key while enrollment is open. Until enrolled, legacy lanterns can still be impersonated.

Authenticated check-ins require verified HTTPS and are restricted to the locally trusted origin. The bundled `lantern_ca.pem` trusts ISRG Root X1 for the default service; certificate verification also requires a working device clock. A failed enrollment, TLS verification, or check-in leaves the lantern using local settings and is retried later. Firmware updates use the separate `ugit` downloader, whose HTTPS verification is not established by this check-in change; a compromised update could still expose a device key.

The last known day/night mode is saved on the device when it changes. After a reboot, the lantern uses that mode and its locally saved brightness until time synchronization succeeds; it then fades to the mode for the current schedule. On a first boot without saved mode, it starts in day mode. Wi-Fi setup status colors remain visible regardless of the saved mode.
Night mode increases wind-driven flicker intensity by 20%; adjust `NIGHT_FLICKER_MULTIPLIER` in `main.py` to change this.
The local timezone offset used for night mode is refreshed at startup and after each successful periodic NTP sync, normally every 12 hours. Failed NTP syncs are retried after 15 minutes.

## Device Setup

1. Install MicroPython on the Pico W and copy the firmware modules from this repository to the device. `main.py` is the startup module.
2. Copy `secrets-example.py` to `secrets.py` and set `WIFI_SSID` and `WIFI_PASSWORD`. The device adds its key to this file after registration. Keep it out of source control and restrict physical access to it.
3. To provision Wi-Fi without editing `secrets.py`, hold the setup button low on GP16 while the device starts. Join the `WindLantern-Setup-<last-four-MAC>` access point and submit the network credentials. Select **Refresh List** if your network is not listed. The setup portal is open and times out after ten minutes.
4. For the multi-lantern dashboard and database setup, follow [testing/setup.md](testing/setup.md).

## Development Checks

The host test suite requires Python 3 and PHP CLI for cross-layer settings checks. The dashboard switch test also requires Node.js:

```sh
python3 -m unittest discover -s testing -v
php testing/test_settings_actions.php
php testing/test_settings_mail.php
php testing/test_fast_update.php
php testing/test_admin_actions.php
php testing/test_lantern_keys.php
node testing/test_fast_update_ui.js
node testing/test_slider_autosave.js
node testing/test_wind_units.js
```

The hardware simulator in `testing/lantern_test.py` requires a MicroPython environment and the lantern hardware connected. The host test suite does not require a Pico.
