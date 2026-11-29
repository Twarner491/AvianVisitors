#!/usr/bin/env bash
# This installs the services that have been selected.
# It is the full first-install path. Updates use reinstall_services.sh.
set -e
trap 'rm -f "${tmpfile-}"' EXIT
trap 'exit 1' SIGINT SIGHUP
tmpfile=$(mktemp)

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
my_dir=$(cd -- "$script_dir/.." && pwd -P)
config_file=/etc/birdnet/birdnet.conf
export USER=$USER
export HOME=$HOME

export PYTHON_VIRTUAL_ENV="$HOME/BirdNET-Pi/birdnet/bin/python3"

install_depends() {
  apt install -y debian-keyring debian-archive-keyring apt-transport-https
  curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/gpg.key' | sudo gpg --yes --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
  curl -1sLf 'https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt' | sudo tee /etc/apt/sources.list.d/caddy-stable.list
  apt -qqq update && apt -qqy upgrade
  echo "icecast2 icecast2/icecast-setup boolean false" | debconf-set-selections
  apt install --no-install-recommends -qqy caddy sqlite3 php-sqlite3 php-fpm php-curl php-xml php-zip php-mbstring php icecast2 \
    pulseaudio avahi-utils sox libsox-fmt-mp3 alsa-utils ffmpeg \
    wget curl unzip bc \
    python3-pip python3-venv python3-pil lsof net-tools inotify-tools
}

set_hostname() {
  if [ "$(hostname)" == "raspberrypi" ];then
    hostnamectl set-hostname birdnetpi
    sed -i 's/raspberrypi/birdnetpi/g' /etc/hosts
  fi
}

update_etc_hosts() {
  sed -ie s/'$(hostname).local'/"$(hostname).local ${BIRDNETPI_URL//https:\/\/} ${WEBTERMINAL_URL//https:\/\/} ${BIRDNETLOG_URL//https:\/\/}"/g /etc/hosts
}

install_scripts() {
  ln -sf ${my_dir}/scripts/* /usr/local/bin/
}

ensure_bundle_sandbox_user() {
  local row uid gid home shell groups group_row group_gid group_members
  if ! getent passwd avian-bundle >/dev/null; then
    useradd --system --user-group --home-dir /nonexistent \
      --shell /usr/sbin/nologin avian-bundle
  fi
  row=$(getent passwd avian-bundle) || return 1
  IFS=: read -r _ _ uid gid _ home shell <<<"$row"
  group_row=$(getent group avian-bundle) || return 1
  IFS=: read -r _ _ group_gid group_members <<<"$group_row"
  groups=$(id -G avian-bundle)
  [ "$uid" != 0 ] && [ "$gid" != 0 ] \
    && [ "$home" = /nonexistent ] \
    && [ "$shell" = /usr/sbin/nologin ] \
    && [ "$group_gid" = "$gid" ] && [ -z "$group_members" ] \
    && [ "$groups" = "$gid" ] \
    || { echo "Unsafe bundle image sandbox account" >&2; return 1; }
}

ensure_bundle_sandbox_root() {
  local path mode
  for path in /var/empty /var/empty/avian-bundle; do
    mode=0755
    [ "$path" != /var/empty/avian-bundle ] || mode=0555
    if [ -e "$path" ] || [ -L "$path" ]; then
      [ -d "$path" ] && [ ! -L "$path" ] \
        && [ "$(stat -c '%u:%g:%a' -- "$path")" = "0:0:${mode#0}" ] \
        || { echo "Unsafe bundle image sandbox root" >&2; return 1; }
    else
      install -d -o root -g root -m "$mode" "$path"
    fi
  done
}

install_avian_controls() {
  local source target admin_init_output bundle_init_output bundle_cli_temp caddy_gid educator_lock forecast_dir
  local auth_state_dir auth_lock bundle_marker station_gid bundle_export_lock
  local coordination_lock lock_policy lock_policy_temp tmpfiles_dir
  while read -r source target; do
    [ -f "${my_dir}/scripts/${source}" ] || continue
    install -o root -g root -m 0755 \
      "${my_dir}/scripts/${source}" "/usr/local/sbin/${target}"
  done <<'EOF'
admin_control.sh avian-admin-control
archive_control.sh avian-archive-control
maintenance_control.sh avian-maintenance-control
update_birdnet.sh avian-update-control
reinstall_services.sh avian-service-refresh
security_refresh.sh avian-security-refresh
generation_runtime_control.sh avian-generation-runtime
link_webroot.sh avian-link-webroot
update_caddyfile.sh avian-caddy-refresh
educators_control.sh avian-educators
EOF

  station_gid=$(id -g "$USER") \
    || { echo "BirdNET-Pi group was not found" >&2; return 1; }
  bundle_export_lock=/run/lock/avian-bundle-export.lock
  tmpfiles_dir=/etc/tmpfiles.d
  lock_policy=$tmpfiles_dir/avian-bundle-locks.conf
  if [ ! -e "$tmpfiles_dir" ] && [ ! -L "$tmpfiles_dir" ]; then
    install -d -o root -g root -m 0755 "$tmpfiles_dir"
  fi
  [ -d "$tmpfiles_dir" ] && [ ! -L "$tmpfiles_dir" ] \
    && [ "$(stat -c '%u:%g:%a' -- "$tmpfiles_dir")" = '0:0:755' ] \
    || { echo "Unsafe tmpfiles directory" >&2; return 1; }
  for coordination_lock in \
    /run/lock/avian-generation.lock "$bundle_export_lock"; do
    if [ -e "$coordination_lock" ] || [ -L "$coordination_lock" ]; then
      [ -f "$coordination_lock" ] && [ ! -L "$coordination_lock" ] \
        && [ "$(stat -c '%u:%h' -- "$coordination_lock")" = '0:1' ] \
        || { echo "Unsafe Avian Visitors coordination lock" >&2; return 1; }
      # Explicit account migration may update a verified live inode; boot may not.
      chgrp "$station_gid" "$coordination_lock"
      chmod 0660 "$coordination_lock"
    fi
  done
  if [ -e "$lock_policy" ] || [ -L "$lock_policy" ]; then
    [ -f "$lock_policy" ] && [ ! -L "$lock_policy" ] \
      && [ "$(stat -c '%u:%g:%a:%h' -- "$lock_policy")" = '0:0:644:1' ] \
      || { echo "Unsafe Avian Visitors tmpfiles policy" >&2; return 1; }
  fi
  lock_policy_temp=$(mktemp "$tmpfiles_dir/.avian-bundle-locks.XXXXXX")
  printf 'f /run/lock/avian-generation.lock :0660 :root :%s -\n' "$station_gid" >"$lock_policy_temp"
  printf 'f /run/lock/avian-bundle-export.lock :0660 :root :%s -\n' "$station_gid" >>"$lock_policy_temp"
  chown root:root "$lock_policy_temp"
  chmod 0644 "$lock_policy_temp"
  mv -fT -- "$lock_policy_temp" "$lock_policy"
  /usr/bin/systemd-tmpfiles --create "$lock_policy"
  [ "$(stat -c '%u:%g:%a:%h' -- /run/lock/avian-generation.lock)" = \
    "0:$station_gid:660:1" ] \
    && [ "$(stat -c '%u:%g:%a:%h' -- "$bundle_export_lock")" = \
      "0:$station_gid:660:1" ] \
    || { echo "Avian Visitors coordination lock policy failed" >&2; return 1; }

  auth_state_dir=/var/lib/avian-visitors
  auth_lock=$auth_state_dir/admin-auth.lock
  if [ -e "$auth_state_dir" ] || [ -L "$auth_state_dir" ]; then
    [ -d "$auth_state_dir" ] && [ ! -L "$auth_state_dir" ] \
      && [ "$(stat -c '%u:%g:%a' -- "$auth_state_dir")" = '0:0:755' ] \
      || { echo "Unsafe admin state directory" >&2; return 1; }
  else
    install -d -o root -g root -m 0755 "$auth_state_dir"
  fi

  [ -f "${my_dir}/avian/scripts/bundle_manager.py" ] \
    && [ -f "${my_dir}/avian/scripts/bundle_species.py" ] \
    && [ -f "${my_dir}/avian/bundles/catalog-v1.json" ] \
    || { echo "Bundle manager release files are missing" >&2; return 1; }
  install -o root -g root -m 0755 \
    "${my_dir}/avian/scripts/bundle_manager.py" /usr/local/sbin/avian-bundle-control
  [ -f "${my_dir}/scripts/avian-bundle" ] \
    || { echo "Bundle command release file is missing" >&2; return 1; }
  bundle_cli_temp=$(mktemp /usr/local/bin/.avian-bundle.XXXXXX)
  install -o root -g root -m 0755 \
    "${my_dir}/scripts/avian-bundle" "$bundle_cli_temp"
  mv -f "$bundle_cli_temp" /usr/local/bin/avian-bundle
  install -d -o root -g root -m 0755 /usr/share/avian-visitors/bundles
  install -o root -g root -m 0644 \
    "${my_dir}/avian/bundles/catalog-v1.json" \
    /usr/share/avian-visitors/bundles/catalog-v1.json
  install -o root -g root -m 0644 \
    "${my_dir}/avian/scripts/bundle_species.py" \
    /usr/share/avian-visitors/bundles/bundle_species.py
  env -i LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin \
    /usr/local/sbin/avian-bundle-control configure-station \
    --user "$USER" --root "$my_dir" --json
  ensure_bundle_sandbox_user
  ensure_bundle_sandbox_root
  if ! bundle_init_output=$(env -i HOME=/root LC_ALL=C \
    PATH=/usr/sbin:/usr/bin:/sbin:/bin \
    /usr/local/sbin/avian-bundle-control initialize --json); then
    printf '%s\n' "$bundle_init_output" >&2
    return 1
  fi
  bundle_marker=$auth_state_dir/bundles-v1.enabled
  if [ -e "$bundle_marker" ] || [ -L "$bundle_marker" ]; then
    [ -f "$bundle_marker" ] && [ ! -L "$bundle_marker" ] \
      && [ "$(stat -c '%u:%g:%a:%h' -- "$bundle_marker")" = '0:0:644:1' ] \
      || { echo "Unsafe bundle provisioning marker" >&2; return 1; }
  else
    install -o root -g root -m 0644 /dev/null "$bundle_marker"
  fi

  if [ -e "$auth_lock" ] || [ -L "$auth_lock" ]; then
    [ -f "$auth_lock" ] && [ ! -L "$auth_lock" ] \
      && [ "$(stat -c '%u:%g:%a:%h' -- "$auth_lock")" = '0:0:600:1' ] \
      || { echo "Unsafe admin state lock" >&2; return 1; }
  else
    install -o root -g root -m 0600 /dev/null "$auth_lock"
  fi
  caddy_gid=$(getent group caddy | awk -F: 'NR == 1 { print $3 }')
  [ -n "$caddy_gid" ] \
    || { echo "Caddy group was not found" >&2; return 1; }
  educator_lock=$auth_state_dir/educators.lock
  if [ ! -e "$educator_lock" ] && [ ! -L "$educator_lock" ]; then
    install -o root -g caddy -m 0660 /dev/null "$educator_lock"
  fi
  [ -f "$educator_lock" ] && [ ! -L "$educator_lock" ] \
    && [ "$(stat -c '%u:%g:%a:%h' -- "$educator_lock")" = \
      "0:$caddy_gid:660:1" ] \
    || { echo "Unsafe Educators coordination lock" >&2; return 1; }
  # Local forecast settings and cache, written by avian/api/forecast.php
  # (php-fpm runs as caddy).
  forecast_dir=/var/lib/avian-forecast
  if [ ! -e "$forecast_dir" ] && [ ! -L "$forecast_dir" ]; then
    install -d -o caddy -g caddy -m 0750 "$forecast_dir"
  fi
  [ -d "$forecast_dir" ] && [ ! -L "$forecast_dir" ] \
    || { echo "Unsafe forecast state directory" >&2; return 1; }
  # Initialize the verifier and atomically provision the derived rate state
  # before the first managed Caddy render. Runtime readers fail closed while
  # either state is absent, so a clean install must not defer this step.
  if ! admin_init_output=$(/usr/local/sbin/avian-admin-control auth-state-init); then
    printf '%s\n' "$admin_init_output" >&2
    return 1
  fi

  # Refresh an archive the owner has already opted into. First-time setup
  # remains a deliberate Settings action.
  if [ -x /usr/local/sbin/avian-archive-control ] \
    && [ -x "${HOME}/bird-archive/archive_to_drive.sh" ]; then
    /usr/local/sbin/avian-archive-control install >/dev/null
  fi
}

install_birdnet_analysis() {
  cat << EOF > $HOME/BirdNET-Pi/templates/birdnet_analysis.service
[Unit]
Description=BirdNET Analysis
[Service]
Restart=always
Type=simple
RestartSec=2
User=${USER}
ExecStart=$PYTHON_VIRTUAL_ENV /usr/local/bin/birdnet_analysis.py
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/birdnet_analysis.service /usr/lib/systemd/system
  systemctl enable birdnet_analysis.service
}

prepare_caddy_webroot() {
  echo "Preparing BirdNET-Pi webroot"
  [[ "${BIRDNET_USER}" =~ ^[A-Za-z_][A-Za-z0-9_-]*$ ]] \
    && getent passwd "${BIRDNET_USER}" >/dev/null \
    || { echo "Invalid BirdNET-Pi user" >&2; return 1; }
  [[ "${EXTRACTED}" =~ ^/[A-Za-z0-9._/-]+$ ]] \
    && [ "${EXTRACTED}" != / ] && [[ "${EXTRACTED}" != *'..'* ]] \
    || { echo "Invalid BirdNET-Pi webroot" >&2; return 1; }
  if ! sudo -u "${BIRDNET_USER}" mkdir -p -- "${EXTRACTED}"; then
    echo "Could not create the BirdNET-Pi webroot" >&2
    return 1
  fi
  [ -d "${EXTRACTED}" ] \
    && sudo -u "${BIRDNET_USER}" test -w "${EXTRACTED}" \
    && sudo -u "${BIRDNET_USER}" test -x "${EXTRACTED}" \
    || { echo "BirdNET-Pi webroot is not writable" >&2; return 1; }
}

create_necessary_dirs() {
  echo "Creating necessary directories"
  [ -d ${EXTRACTED} ] || sudo -u ${USER} mkdir -p ${EXTRACTED}
  [ -d ${EXTRACTED}/By_Date ] || sudo -u ${USER} mkdir -p ${EXTRACTED}/By_Date
  [ -d ${EXTRACTED}/Charts ] || sudo -u ${USER} mkdir -p ${EXTRACTED}/Charts
  [ -d ${PROCESSED} ] || sudo -u ${USER} mkdir -p ${PROCESSED}
  [ -d $RECS_DIR/StreamData ] || sudo -u ${USER} mkdir -p $RECS_DIR/StreamData
  [ -L ${EXTRACTED}/spectrogram.png ] || sudo -u ${USER} ln -sf ${RECS_DIR}/StreamData/spectrogram.png ${EXTRACTED}/spectrogram.png

  sudo -u ${USER} ln -fs $my_dir/exclude_species_list.txt $my_dir/scripts
  sudo -u ${USER} ln -fs $my_dir/confirmed_species_list.txt $my_dir/scripts
  sudo -u ${USER} ln -fs $my_dir/include_species_list.txt $my_dir/scripts
  sudo -u ${USER} ln -fs $my_dir/whitelist_species_list.txt $my_dir/scripts
  sudo -u ${USER} ln -fs $my_dir/homepage/* ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/model/labels.txt ${my_dir}/scripts
  sudo -u ${USER} ln -fs $my_dir/scripts ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/play.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/spectrogram.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/overview.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/stats.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/todays_detections.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/history.php ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/scripts/weekly_report.php ${EXTRACTED}
  if [ ! -x /usr/local/sbin/avian-link-webroot ]; then
    echo "AvianVisitors webroot helper is not installed" >&2
    return 1
  fi
  if ! /usr/local/sbin/avian-link-webroot "${my_dir}" "${EXTRACTED}" "${USER}"; then
    echo "Could not create the AvianVisitors webroot links" >&2
    return 1
  fi
  sudo -u ${USER} ln -fs ${HOME}/phpsysinfo ${EXTRACTED}
  sudo -u ${USER} ln -fs $my_dir/templates/phpsysinfo.ini ${HOME}/phpsysinfo/
  sudo -u ${USER} ln -fs $my_dir/templates/green_bootstrap.css ${HOME}/phpsysinfo/templates/
  sudo -u ${USER} ln -fs $my_dir/templates/index_bootstrap.html ${HOME}/phpsysinfo/templates/html
  sudo -u ${USER} ln -sf $my_dir/model/labels_nm/labels_en.txt $my_dir/model/labels_flickr.txt
  chmod -R g+rw ${RECS_DIR}
}

generate_BirdDB() {
  echo "Generating BirdDB.txt"
  if ! [ -f $my_dir/BirdDB.txt ];then
    sudo -u ${USER} touch $my_dir/BirdDB.txt
    echo "Date;Time;Sci_Name;Com_Name;Confidence;Lat;Lon;Cutoff;Week;Sens;Overlap" | sudo -u ${USER} tee -a $my_dir/BirdDB.txt
  elif ! grep Date $my_dir/BirdDB.txt;then
    sudo -u ${USER} sed -i '1 i\Date;Time;Sci_Name;Com_Name;Confidence;Lat;Lon;Cutoff;Week;Sens;Overlap' $my_dir/BirdDB.txt
  fi
  chown $USER:$USER ${my_dir}/BirdDB.txt && chmod g+rw ${my_dir}/BirdDB.txt
}

set_login() {
  if ! [ -d /etc/lightdm ];then
    systemctl set-default multi-user.target
    ln -fs /lib/systemd/system/getty@.service /etc/systemd/system/getty.target.wants/getty@tty1.service
    if ! [ -d /etc/systemd/system/getty@tty1.service.d ];then
      mkdir /etc/systemd/system/getty@tty1.service.d
    fi
    cat > /etc/systemd/system/getty@tty1.service.d/autologin.conf << EOF
[Service]
ExecStart=
ExecStart=-/sbin/agetty --autologin $USER --noclear %I \$TERM
EOF
  fi
}

install_recording_service() {
  echo "Installing birdnet_recording.service"
  cat << EOF > $HOME/BirdNET-Pi/templates/birdnet_recording.service
[Unit]
Description=BirdNET Recording
[Service]
Restart=always
Type=simple
RestartSec=3
User=${USER}
ExecStart=/usr/local/bin/birdnet_recording.sh
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/birdnet_recording.service /usr/lib/systemd/system
  systemctl enable birdnet_recording.service
}

install_custom_recording_service() {
  echo "Installing custom_recording.service"
  cat << EOF > $HOME/BirdNET-Pi/templates/custom_recording.service
[Unit]
Description=BirdNET Custom Recording
[Service]
Restart=always
Type=simple
RestartSec=3
User=${USER}
ExecStart=/usr/local/bin/custom_recording.sh
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/custom_recording.service /usr/lib/systemd/system
}

install_Caddyfile() {
  systemctl enable caddy
  usermod -aG "$USER" caddy
  usermod -aG video caddy
  chmod g+rx "$HOME"
  "${my_dir}/scripts/update_caddyfile.sh"
}

install_avahi_aliases() {
  cat << 'EOF' > $HOME/BirdNET-Pi/templates/avahi-alias@.service
[Unit]
Description=Publish %I as alias for %H.local via mdns
After=network.target network-online.target
Requires=network-online.target
[Service]
Restart=always
RestartSec=3
Type=simple
ExecStart=/bin/bash -c "/usr/bin/avahi-publish -a -R %I $(hostname -I |cut -d' ' -f1)"
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/avahi-alias@.service /usr/lib/systemd/system
  systemctl enable avahi-alias@"$(hostname)".local.service
  # symbolic link does not work here, so just copy
  cp -f $HOME/BirdNET-Pi/templates/http.service /etc/avahi/services/
  systemctl restart avahi-daemon.service
}

install_birdnet_stats_service() {
  cat << EOF > $HOME/BirdNET-Pi/templates/birdnet_stats.service
[Unit]
Description=BirdNET Stats
[Service]
Restart=on-failure
RestartSec=5
Type=simple
User=${USER}
ExecStart=$HOME/BirdNET-Pi/birdnet/bin/streamlit run $HOME/BirdNET-Pi/scripts/plotly_streamlit.py --browser.gatherUsageStats false --server.address localhost --server.baseUrlPath "/stats"

[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/birdnet_stats.service /usr/lib/systemd/system
  systemctl enable birdnet_stats.service
}

install_spectrogram_service() {
  cat << EOF > $HOME/BirdNET-Pi/templates/spectrogram_viewer.service
[Unit]
Description=BirdNET-Pi Spectrogram Viewer
[Service]
Restart=always
RestartSec=10
Type=simple
User=${USER}
ExecStart=/usr/local/bin/spectrogram.sh
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/spectrogram_viewer.service /usr/lib/systemd/system
  systemctl enable spectrogram_viewer.service
}

install_chart_viewer_service() {
  echo "Installing the chart_viewer.service"
  cat << EOF > $HOME/BirdNET-Pi/templates/chart_viewer.service
[Unit]
Description=BirdNET-Pi Chart Viewer Service
[Service]
Restart=always
RestartSec=120
Type=simple
User=$USER
ExecStart=$PYTHON_VIRTUAL_ENV /usr/local/bin/daily_plot.py --daemon --sleep 2
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/chart_viewer.service /usr/lib/systemd/system
  systemctl enable chart_viewer.service
}

install_gotty_logs() {
  sudo -u ${USER} ln -sf $my_dir/templates/gotty \
    ${HOME}/.gotty
  sudo -u ${USER} ln -sf $my_dir/templates/bashrc \
    ${HOME}/.bashrc
  cat << EOF > $HOME/BirdNET-Pi/templates/birdnet_log.service
[Unit]
Description=BirdNET Analysis Log
[Service]
Restart=on-failure
RestartSec=3
Type=simple
User=${USER}
Environment=TERM=xterm-256color
ExecStart=/usr/local/bin/gotty --address localhost -p 8080 --path log --title-format "BirdNET-Pi Log" birdnet_log.sh
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/birdnet_log.service /usr/lib/systemd/system
  systemctl enable birdnet_log.service
  cat << EOF > $HOME/BirdNET-Pi/templates/web_terminal.service
[Unit]
Description=BirdNET-Pi Web Terminal
[Service]
Restart=on-failure
RestartSec=3
Type=simple
User=${USER}
Environment=TERM=xterm-256color
ExecStart=/usr/local/bin/gotty --address localhost -w -p 8888 --path terminal --title-format "BirdNET-Pi Terminal" bash -c 'read -p "Login: " username && [[ "\$username" =~ ^[-_.a-z0-9]{1,30}$ ]] && su --pty -l \$username'
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/web_terminal.service /usr/lib/systemd/system
  systemctl enable web_terminal.service
}

configure_caddy_php() {
  echo "Configuring PHP for Caddy"
  sed -i 's/www-data/caddy/g' /etc/php/*/fpm/pool.d/www.conf
  systemctl restart php\*-fpm.service
}

install_phpsysinfo() {
  if [ -d "${HOME}/phpsysinfo/.git" ]; then
    return 0
  fi
  sudo -u "${USER}" git clone https://github.com/phpsysinfo/phpsysinfo.git \
    "${HOME}/phpsysinfo"
}

config_icecast() {
  if [ -f /etc/icecast2/icecast.xml ];then
    cp /etc/icecast2/icecast.xml{,.prebirdnetpi}
  fi
  sed -i 's/>admin</>birdnet</g' /etc/icecast2/icecast.xml
  passwords=("source-" "relay-" "admin-" "master-" "")
  for i in "${passwords[@]}";do
  sed -i "s/<${i}password>.*<\/${i}password>/<${i}password>${ICE_PWD}<\/${i}password>/g" /etc/icecast2/icecast.xml
  done
  sed -i 's|<!-- <bind-address>.*|<bind-address>127.0.0.1</bind-address>|;s|<!-- <shoutcast-mount>.*|<shoutcast-mount>/stream</shoutcast-mount>|' /etc/icecast2/icecast.xml

  systemctl enable icecast2.service
}

install_livestream_service() {
  cat << EOF > $HOME/BirdNET-Pi/templates/livestream.service
[Unit]
Description=BirdNET-Pi Live Stream
After=network-online.target
Requires=network-online.target
[Service]
Restart=always
Type=simple
RestartSec=3
User=${USER}
ExecCondition=/usr/local/bin/livestream.sh --check
ExecStart=/usr/local/bin/livestream.sh
[Install]
WantedBy=multi-user.target
EOF
  ln -sf $HOME/BirdNET-Pi/templates/livestream.service /usr/lib/systemd/system
  systemctl enable livestream.service
}

install_cron_template() {
  local line
  while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in ''|'#'*) continue ;; esac
    # Keep operator schedules, while treating reboot cleanup as a separate job.
    if ! awk -v wanted="$line" '
      function identity(line, fields, user_field) {
        sub(/^[[:space:]]*#[[:space:]]*/, "", line)
        split(line, fields)
        user_field = fields[1] ~ /^@/ ? 2 : 6
        return (fields[1] == "@reboot") SUBSEP fields[user_field] SUBSEP fields[user_field + 1]
      }
      /^#birdnet$/ { marked=1; next }
      marked && identity($0) == identity(wanted) { found=1 }
      { marked=0 }
      END { exit !found }
    ' /etc/crontab; then
      # uninstall.sh removes each marker together with the following job.
      printf '#birdnet\n%s\n' "$line" >> /etc/crontab
    fi
  done < <(sed "s/\$USER/$USER/g" "$1")
}

install_cleanup_cron() {
  install_cron_template "$my_dir/templates/cleanup.cron"
}

install_weekly_cron() {
  install_cron_template "$my_dir/templates/weekly_report.cron"
}

install_automatic_update_cron() {
  install_cron_template "$my_dir/templates/automatic_update.cron"
}

chown_things() {
  chown -R $USER:$USER $HOME/Bird*
}

increase_caddy_timeout() {
  mkdir -p /etc/systemd/system/caddy.service.d
  cat << EOF > /etc/systemd/system/caddy.service.d/10-avian-timeout.conf
[Service]
TimeoutSec=300s
EOF
  systemctl daemon-reload
}

validate_install_database() {
  [ -f "${my_dir}/scripts/birds.db" ] && [ ! -L "${my_dir}/scripts/birds.db" ] \
    && sqlite3 -readonly "${my_dir}/scripts/birds.db" \
      'SELECT Date, Time, Sci_Name, Com_Name, Confidence, Lat, Lon, Cutoff, Week, Sens, Overlap, File_Name FROM detections LIMIT 1;' >/dev/null \
    || { echo "Existing detections database is invalid or unsafe; left untouched. Repair it before retrying." >&2; return 1; }
}

install_services() {
  if [ -e "${my_dir}/scripts/birds.db" ] || [ -L "${my_dir}/scripts/birds.db" ]; then
    validate_install_database || return 1
  fi
  prepare_caddy_webroot
  set_hostname
  update_etc_hosts
  set_login
  install_tmp_mount

  install_depends
  install_scripts
  install_avian_controls
  install_avahi_aliases
  install_birdnet_analysis
  install_birdnet_stats_service
  install_recording_service
  install_custom_recording_service # But does not enable
  install_spectrogram_service
  install_chart_viewer_service
  install_gotty_logs
  install_phpsysinfo
  install_livestream_service
  install_birdnet_mount
  install_cleanup_cron
  install_weekly_cron
  install_automatic_update_cron
  increase_caddy_timeout

  create_necessary_dirs
  generate_BirdDB
  configure_caddy_php
  config_icecast
  # createdb.sh deliberately drops detections for clear-all; never do that on a retry.
  if [ ! -e "${my_dir}/scripts/birds.db" ] && [ ! -L "${my_dir}/scripts/birds.db" ]; then
    USER=$USER HOME=$HOME "${my_dir}/scripts/createdb.sh"
    validate_install_database || return 1
  fi
}

if [ -f "${config_file}" ];then
  # shellcheck source=/dev/null
  source "${config_file}"
  source "${my_dir}/scripts/install_helpers.sh"
  install_services
  chown_things
  /usr/local/sbin/avian-security-refresh
  install_Caddyfile
  case "${AVIAN_INSTALL_EDUCATORS:-0}" in
    0) ;;
    1) /usr/local/sbin/avian-educators enable ;;
    *) echo "Invalid Educators install selection" >&2; exit 1 ;;
  esac
else
  echo "Unable to find a configuration file. Please make sure that $config_file exists."
fi
