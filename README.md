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
- `html/lantern_checkin.php` identifies an active lantern by its Wi-Fi MAC address and returns its current settings and any queued firmware-update request.

The settings flow is:

1. Firmware defaults are defined in `lantern_config.py`.
2. At startup, the device loads and normalizes `config.json`.
3. The device periodically checks in with the configured settings endpoint. Valid remote values update the local settings; invalid or missing values keep their current fallback.
4. The resulting settings are saved to `config.json` when they change.

If the server cannot be reached, the device continues using its local settings. The firmware also refreshes weather data periodically and uses the configured address to resolve its location and timezone.

The last known day/night mode is saved on the device when it changes. After a reboot, the lantern uses that mode and its locally saved brightness until time synchronization succeeds; it then fades to the mode for the current schedule. On a first boot without saved mode, it starts in day mode. Wi-Fi setup status colors remain visible regardless of the saved mode.
Night mode increases wind-driven flicker intensity by 20%; adjust `NIGHT_FLICKER_MULTIPLIER` in `main.py` to change this.
The local timezone offset used for night mode is refreshed at startup and after each successful periodic NTP sync, normally every 12 hours. Failed NTP syncs are retried after 15 minutes.

## Device Setup

1. Install MicroPython on the Pico W and copy the firmware modules from this repository to the device. `main.py` is the startup module.
2. Copy `secrets-example.py` to `secrets.py` and set `WIFI_SSID` and `WIFI_PASSWORD`. Keep the completed `secrets.py` out of source control.
3. To provision Wi-Fi without editing `secrets.py`, hold the setup button low on GP16 while the device starts. Join the `WindLantern-Setup-<last-four-MAC>` access point and submit the network credentials. Select **Refresh networks** if your network is not listed. The setup portal is open and times out after ten minutes.
4. For the multi-lantern dashboard and database setup, follow [testing/setup.md](testing/setup.md).

## Development Checks

The host test suite requires Python 3 and PHP CLI for cross-layer settings checks:

```sh
python3 -m unittest discover -s testing -v
php testing/test_settings_actions.php
php testing/test_admin_actions.php
```

The hardware simulator in `testing/lantern_test.py` requires a MicroPython environment and the lantern hardware connected. The host test suite does not require a Pico.
