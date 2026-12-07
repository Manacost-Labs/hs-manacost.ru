#!/usr/bin/env bash
set -euo pipefail

usage() {
  cat <<'EOF'
Usage:
  ./ops/deploy.sh test [--apply]
  ./ops/deploy.sh production [--apply --confirm-production]

Without --apply, rsync runs in dry-run mode.
EOF
}

if [[ $# -lt 1 ]]; then
  usage
  exit 2
fi

environment="$1"
shift
apply=false
confirm_production=false

for argument in "$@"; do
  case "$argument" in
    --apply) apply=true ;;
    --confirm-production) confirm_production=true ;;
    *) usage; exit 2 ;;
  esac
done

case "$environment" in
  test) target_root='/var/www/koloda/data/www/test-hs-manacost-wordpress' ;;
  production) target_root='/var/www/koloda/data/www/hs-manacost.ru' ;;
  *) usage; exit 2 ;;
esac

if [[ "$environment" == production && "$apply" == true && "$confirm_production" != true ]]; then
  echo 'Production deployment requires --confirm-production.' >&2
  exit 2
fi

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
if [[ ! -f "$target_root/wp-config.php" || ! -d "$target_root/wp-content" ]]; then
  echo "Refusing to deploy: target is not a WordPress installation: $target_root" >&2
  exit 1
fi

# Match the CI deploy helper's nightly writer exclusions.
hs_tooltip_runtime_files=(
  'hs_dictionary.json'
  'hs_dictionary.bak.json'
  'hs_bgs_dictionary.json'
  'assets/hs-tooltip-bgs-catalog.json'
)

rsync_args=(-a --itemize-changes)
if [[ "$environment" == production ]]; then
  rsync_args+=(--chown=root:koloda '--chmod=go-w,ug-s' --ignore-times --no-links --no-devices --no-specials)
  if [[ "$apply" == true ]]; then
    untracked="$(git -C "$repo_root" ls-files --others -- wordpress public)"
    if [[ -n "$untracked" ]] || ! git -C "$repo_root" diff --quiet HEAD -- wordpress public; then
      echo 'Refusing a modified, untracked or ignored production payload.' >&2
      exit 1
    fi
    for directory in '/var/www/koloda/data' '/var/www/koloda/data/www'; do
      if [[ -L "$directory" || ! -k "$directory" || "$(stat -c '%u' "$directory")" != 0 ]]; then
        echo 'Production WordPress ancestor protection is missing.' >&2
        exit 1
      fi
    done
    if [[ "$(realpath -e "$target_root")" != "$target_root" || -L "$target_root/wp-content" ]] ||
      sudo -u koloda -- test -w "$target_root" ||
      sudo -u koloda -- test -w "$target_root/wp-content"; then
      echo 'WordPress must not be able to replace production code directories.' >&2
      exit 1
    fi
    protected_directories=(
      "$target_root" "$target_root/wp-content" "$target_root/wp-content/plugins"
      "$target_root/wp-content/themes" "$target_root/wp-content/mu-plugins"
      "$target_root/wp-content/themes/Newspaper_new" "$target_root/pwa-icons"
      "$target_root/wp-content/plugins/hs-tooltip/assets"
    )
    for directory in "$repo_root"/wordpress/plugins/*; do
      [[ -d "$directory" ]] || continue
      protected_directories+=("$target_root/wp-content/plugins/${directory##*/}")
    done
    for directory in "${protected_directories[@]}"; do
      [[ -e "$directory" || -L "$directory" ]] || continue
      if [[ ! -d "$directory" || -L "$directory" || "$(stat -c '%u' "$directory")" != 0 ]]; then
        echo "Refusing an unprotected production destination: $directory" >&2
        exit 1
      fi
      if sudo -u koloda -- test -w "$directory"; then
        case "$directory" in
          "$target_root/wp-content/plugins/hs-tooltip"|"$target_root/wp-content/plugins/hs-tooltip/assets")
            [[ -k "$directory" ]] || exit 1 ;;
          *) echo "Refusing an app-writable production destination: $directory" >&2; exit 1 ;;
        esac
      fi
    done
    app_uid="$(id -u koloda)"
    for runtime_file in "${hs_tooltip_runtime_files[@]}"; do
      runtime_path="$target_root/wp-content/plugins/hs-tooltip/$runtime_file"
      [[ -e "$runtime_path" || -L "$runtime_path" ]] || continue
      if [[ -L "$runtime_path" || ! -f "$runtime_path" || "$(stat -c '%u' "$runtime_path")" != "$app_uid" ]]; then
        echo "Refusing an unsafe production tooltip data file: $runtime_path" >&2
        exit 1
      fi
    done
    command -v setfacl >/dev/null
  fi
fi
if [[ "$apply" != true ]]; then
  rsync_args+=(--dry-run)
fi

if [[ "$apply" == true ]]; then
  backup_root="/var/backups/hs-manacost-deploy/${environment}/$(date -u +%Y%m%dT%H%M%SZ)"
  sudo mkdir -p "$backup_root"
  backup_paths=(wp-content/mu-plugins wp-content/themes/Newspaper_new)
  for plugin_dir in "$repo_root"/wordpress/plugins/*; do
    [[ -d "$plugin_dir" ]] || continue
    backup_paths+=("wp-content/plugins/$(basename "$plugin_dir")")
  done
  for relative_path in "${backup_paths[@]}"; do
    if [[ -e "$target_root/$relative_path" ]]; then
      sudo mkdir -p "$backup_root/$(dirname "$relative_path")"
      sudo cp -a "$target_root/$relative_path" "$backup_root/$relative_path"
    fi
  done
  echo "Backup: $backup_root"
fi

sync_tree() {
  local source="$1"
  local destination="$2"
  shift 2
  if [[ "$apply" == true ]]; then
    sudo mkdir -p "$destination"
  fi
  sudo rsync "${rsync_args[@]}" "$@" "$source/" "$destination/"
}

sync_tree "$repo_root/wordpress/mu-plugins" "$target_root/wp-content/mu-plugins"

for plugin_dir in "$repo_root"/wordpress/plugins/*; do
  [[ -d "$plugin_dir" ]] || continue
  plugin_name="$(basename "$plugin_dir")"
  plugin_target="$target_root/wp-content/plugins/$plugin_name"
  if [[ "$plugin_name" != hs-tooltip ]]; then
    sync_tree "$plugin_dir" "$plugin_target"
    continue
  fi
  runtime_excludes=()
  for runtime_file in "${hs_tooltip_runtime_files[@]}"; do
    runtime_excludes+=("--exclude=/$runtime_file" "--exclude=/$runtime_file.tmp*")
  done
  (
    if [[ "$environment" == production && "$apply" == true ]]; then
      data_dirs=("$plugin_target" "$plugin_target/assets")
      restore_tooltip_writes() {
        local result=$1 data_dir
        trap - EXIT
        for data_dir in "${data_dirs[@]}"; do
          [[ -e "$data_dir" || -L "$data_dir" ]] || continue
          if [[ -d "$data_dir" && ! -L "$data_dir" && "$(stat -c '%u' "$data_dir")" == 0 ]]; then
            sudo chmod +t -- "$data_dir" && sudo setfacl -m u:koloda:rwx -- "$data_dir" || result=1
          else
            result=1
          fi
        done
        exit "$result"
      }
      trap 'restore_tooltip_writes "$?"' EXIT
      for data_dir in "${data_dirs[@]}"; do
        [[ ! -d "$data_dir" ]] || sudo chmod go-w -- "$data_dir"
      done
    fi
    sync_tree "$plugin_dir" "$plugin_target" "${runtime_excludes[@]}"
    for runtime_file in "${hs_tooltip_runtime_files[@]}"; do
      if [[ -f "$plugin_dir/$runtime_file" ]] && ! sudo test -e "$plugin_target/$runtime_file"; then
        if [[ "$apply" == true ]]; then
          sudo install -D -o koloda -g koloda -m 0644 "$plugin_dir/$runtime_file" "$plugin_target/$runtime_file"
        else
          echo "would seed $plugin_target/$runtime_file"
        fi
      fi
    done
    if [[ "$environment" == production && "$apply" == true ]]; then
      restore_tooltip_writes 0
    fi
  )
done

sync_tree "$repo_root/wordpress/themes/Newspaper_new" "$target_root/wp-content/themes/Newspaper_new"
if [[ "$environment" == production ]]; then
  # Do not let rsync change the ownership or permissions of the document root.
  for public_file in "$repo_root"/public/*; do
    [[ -f "$public_file" && ! -L "$public_file" ]] || continue
    if [[ "$apply" == true ]]; then
      sudo install -o root -g koloda -m 0644 "$public_file" "$target_root/$(basename "$public_file")"
    else
      echo "would install $target_root/$(basename "$public_file")"
    fi
  done
  sync_tree "$repo_root/public/pwa-icons" "$target_root/pwa-icons"
else
  sync_tree "$repo_root/public" "$target_root"
fi

if [[ "$apply" == true ]]; then
  if [[ "$environment" == test ]]; then
    sudo chown -R koloda:koloda \
      "$target_root/wp-content/mu-plugins" \
      "$target_root/wp-content/themes/Newspaper_new"
    for plugin_dir in "$repo_root"/wordpress/plugins/*; do
      [[ -d "$plugin_dir" ]] || continue
      sudo chown -R koloda:koloda "$target_root/wp-content/plugins/$(basename "$plugin_dir")"
    done
    for public_file in "$repo_root"/public/*; do
      [[ -f "$public_file" ]] || continue
      sudo chown koloda:koloda "$target_root/$(basename "$public_file")"
    done
  fi
  echo "Deployment to $environment completed. Run the smoke checks before proceeding."
else
  echo "Dry run for $environment completed. Add --apply to deploy."
fi
