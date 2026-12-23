#!/usr/bin/env bash

installer_args=()
case "$#" in
  0) ;;
  1)
    [ "$1" = --educators ] \
      || { echo "Usage: $0 [--educators]" >&2; exit 64; }
    installer_args=(--educators)
    ;;
  *) echo "Usage: $0 [--educators]" >&2; exit 64 ;;
esac

if [ "$EUID" == 0 ]
  then echo "Please run as a non-root user."
  exit
fi

if [ "$(uname -m)" != "aarch64" ] && [ "$(uname -m)" != "x86_64" ];then
  echo "BirdNET-Pi requires a 64-bit OS.
It looks like your operating system is using $(uname -m),
but would need to be aarch64."
  exit 1
fi

PY_VERSION=$(python3 -c "import sys; print(f'{sys.version_info[0]}{sys.version_info[1]}')")
if [ "${PY_VERSION}" == "39" ] ;then
  echo "### BirdNET-Pi requires a newer OS. Bullseye is deprecated, please use Bookworm. ###"
  [ -z "${FORCE_BULLSEYE}" ] && exit
fi

# we require passwordless sudo
sudo -K
if ! sudo -n true; then
    echo "Passwordless sudo is not working. Aborting"
    exit
fi

# Simple new installer
HOME=$HOME
USER=$USER

export HOME=$HOME
export USER=$USER

PACKAGES_MISSING=
for cmd in git jq ; do
  if ! which $cmd &> /dev/null;then
      PACKAGES_MISSING="${PACKAGES_MISSING} $cmd"
  fi
done
if [[ ! -z $PACKAGES_MISSING ]] ; then
  sudo apt update
  sudo apt -y install $PACKAGES_MISSING
fi

branch=avian-visitors
repository=https://github.com/white111/AvianVisitors_Weather.git
install_dir="$HOME/BirdNET-Pi"
if [ -e "$install_dir" ] || [ -L "$install_dir" ]; then
  echo "Cannot resume automatically: $install_dir already exists and may contain an older installer that resets detections." >&2
  echo "Do not delete it. Preserve your data and review the existing installation log before choosing a recovery path." >&2
  exit 1
fi
git clone -b "$branch" --depth=1 "$repository" "$install_dir" || exit 1

if "$install_dir/scripts/install_birdnet.sh" "${installer_args[@]}"; then
  echo "Installation completed successfully"
  sudo reboot
else
  echo "The installation exited unsuccessfully."
  exit 1
fi
