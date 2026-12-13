#!/usr/bin/env bash
# Install the weather sensor service, prepare the local forecast and sensor
# settings, and publish the collage weather badge.
# Run on the Pi from the repo:  bash ~/BirdNET-Pi/avian/thermopro/install.sh
# Safe to run again after every update: it restarts the service on new code
# and keeps the receiver chosen last time.
#
# Where the readings come from (remembered in /etc/avian/thermopro.env):
#   --esp32 [URL]  the ESP32 weather receiver (default http://weather-rx.local/pibird.json);
#                  the Pi listens to no radio
#   --radio        the Pi's own RXB6 on GPIO and/or RTL-SDR dongle
set -euo pipefail

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
user=${SUDO_USER:-$(id -un)}
env_file=/etc/avian/thermopro.env
unit=/etc/systemd/system/avian-thermopro.service
default_esp32_url=http://weather-rx.local/pibird.json

want_source=''
want_url=''
while [ $# -gt 0 ]; do
  case "$1" in
    --esp32)
      want_source=esp32
      if [ $# -gt 1 ] && [[ "$2" == http://* || "$2" == https://* ]]; then want_url=$2; shift; fi
      ;;
    --radio) want_source=radio ;;
    *) echo "Unknown option: $1 (use --esp32 [URL] or --radio)" >&2; exit 2 ;;
  esac
  shift
done

if [ ! -f "$env_file" ]; then
  sudo install -d -m 0755 /etc/avian
  echo 'THERMOPRO_ARGS=--gpio 27 --units F --print' | sudo tee "$env_file" >/dev/null
  echo "Wrote $env_file (GPIO, units and receivers; name sensors in Settings > Weather sensors)."
fi

# Set KEY=VALUE in the env file, replacing an existing line.
set_env() {
  if grep -q "^$1=" "$env_file"; then
    sudo sed -i "s#^$1=.*#$1=$2#" "$env_file"
  else
    echo "$1=$2" | sudo tee -a "$env_file" >/dev/null
  fi
}
if [ -n "$want_source" ]; then
  set_env WEATHER_SOURCE "$want_source"
  if [ "$want_source" = esp32 ]; then
    set_env ESP32_URL "${want_url:-$(grep -oP '^ESP32_URL=\K.*' "$env_file" || echo "$default_esp32_url")}"
  fi
fi
source_now=$(grep -oP '^WEATHER_SOURCE=\K.*' "$env_file" || echo radio)

# An older hand-installed bridge (pibird_bridge/pibird-esp32.service) wrote the
# same file; this service replaces it.
if systemctl list-unit-files pibird-esp32.service 2>/dev/null | grep -q '^pibird-esp32'; then
  sudo systemctl disable --now pibird-esp32.service 2>/dev/null || true
  echo "Turned off the old pibird-esp32 bridge service; avian-thermopro does its job now."
fi

if [ "$source_now" = esp32 ]; then
  esp32_url=$(grep -oP '^ESP32_URL=\K.*' "$env_file" || echo "$default_esp32_url")
  units=$(grep -oP -- '--units \K[FC]' "$env_file" || echo F)
  echo "Weather readings come from the ESP32 receiver at $esp32_url (the Pi's radios stay off)."
  if ! getent hosts "$(echo "$esp32_url" | sed -E 's#^[a-z]+://([^/:]+).*#\1#')" >/dev/null; then
    echo "WARNING: the Pi cannot resolve that name. Rerun with the receiver's IP address:"
    echo "  bash $repo/avian/thermopro/install.sh --esp32 http://192.168.x.y/pibird.json"
  fi
  exec_line="/usr/bin/python3 $repo/avian/thermopro/esp32_bridge.py --url \${ESP32_URL} --units $units"
  description="AvianVisitors weather badge fed by the ESP32 weather receiver"
else
  # An RTL2832U dongle (R820T/R820T2 tuner) becomes the receiver: rtl_433 hears the
  # AcuRite and ThermoPro far better than the RXB6 and also the 915 MHz La Crosse
  # sensors, taking turns between the two bands and then resting (off, cool) for
  # a minute each round. A streaming dongle deafens the RXB6, so the RXB6 listens
  # only while the dongle rests or is missing.
  echo "Installing lgpio (RXB6) and rtl_433 (RTL-SDR dongle)..."
  sudo apt-get install -y python3-lgpio rtl-sdr rtl-433
  if lsusb 2>/dev/null | grep -qiE '0bda:(2838|2832)'; then
    echo "RTL-SDR dongle found."
    # Linux claims these dongles as TV tuners; release it for rtl_433.
    if lsmod | grep -q '^dvb_usb_rtl28xxu'; then
      sudo modprobe -r dvb_usb_rtl28xxu rtl2832_sdr rtl2832 2>/dev/null || true
    fi
    if ! grep -q -- '--rtl433' "$env_file"; then
      sudo sed -i 's/^THERMOPRO_ARGS=\(.*\)$/THERMOPRO_ARGS=\1 --rtl433 --rtl433-freq 433.92M --rtl433-freq 915M/' "$env_file"
      echo "Switched to the RTL-SDR receiver, taking turns on 433.92 MHz and 915 MHz, in $env_file."
    elif grep -q -- '--rtl433 --no-gpio' "$env_file"; then
      # Older installs turned the RXB6 off entirely; now it covers the dongle's rests.
      sudo sed -i 's/--rtl433 --no-gpio/--rtl433/' "$env_file"
      echo "The RXB6 now listens while the dongle rests ($env_file)."
    fi
  else
    echo "No RTL-SDR dongle plugged in; using the RXB6 on GPIO."
  fi
  exec_line="/usr/bin/python3 $repo/avian/thermopro/thermopro_rx.py \$THERMOPRO_ARGS"
  description="AvianVisitors weather sensor receiver (RXB6 on GPIO / RTL-SDR)"
fi

sed -e "s#__USER__#${user}#g" -e "s#__REPO__#${repo}#g" \
  -e "s#__EXEC__#${exec_line}#" -e "s#__DESCRIPTION__#${description}#" \
  "$repo/avian/thermopro/avian-thermopro.service" | sudo tee "$unit" >/dev/null
sudo systemctl daemon-reload
sudo systemctl enable avian-thermopro.service
sudo systemctl restart avian-thermopro.service

echo "Preparing forecast and sensor settings storage..."
if [ ! -d /var/lib/avian-forecast ]; then
  sudo install -d -o caddy -g caddy -m 0750 /var/lib/avian-forecast
fi

echo "Publishing the badge files and API endpoints..."
sudo "$repo/scripts/link_webroot.sh"
sudo "$repo/scripts/update_caddyfile.sh"

echo
echo "Done. Watch readings with:  journalctl -fu avian-thermopro"
echo "Name or hide sensors in the pibird menu: Settings > Weather sensors."
