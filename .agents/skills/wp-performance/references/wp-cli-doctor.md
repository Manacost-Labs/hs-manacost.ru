# WP-CLI doctor (`wp doctor`)

Use the [WP-CLI Doctor command reference](https://github.com/wp-cli/doctor-command). Review local checks and their side effects before running them. Package installation changes the environment and requires separate scope.

## Install (if missing)

- `wp package install wp-cli/doctor-command`

Docs:

- Default checks: https://make.wordpress.org/cli/handbook/doctor-default-checks/
- Customize checks: https://make.wordpress.org/cli/handbook/guides/doctor/doctor-customize-config/

## Recommended usage

1. `wp doctor list` shows the names available in this installation.
2. Select a listed check, e.g. `wp doctor check autoload-options-size`. An empty selection exits with an error.
3. For an approved complete run use `wp doctor check --all`. Add `--spotlight` to filter the output. Record the command, selected checks and exit status. Missing packages or skipped checks leave a verification gap.

Especially relevant to performance:

- `autoload-options-size` (autoloaded options threshold)
- `constant-savequeries-falsy` / `constant-wp-debug-falsy` (avoid perf-costly debug flags in prod)
- cron checks (count/duplicates)

