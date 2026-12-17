#!/usr/bin/env bash
#
# Upsun deploy hook. Same sequence as the manual prod deploy.
# drush deploy = updatedb, config:import, cache:rebuild, deploy:hook; it stops at the first error.
#
set -euo pipefail

# Checked with SQL, not drush status: right after a contrib upgrade the cached
# container can point to removed classes, and a full bootstrap fails.
# On its own line so set -e stops the deploy if the database does not answer.
tables="$(drush sql:query "SHOW TABLES LIKE 'key_value'")"
if [[ "$tables" != *key_value* ]]; then
  echo "Drupal not installed. Skipping standard Drupal deploy steps"
  exit 0
fi

# Drop the cached container so drush builds one that matches the new code
# (removed classes after contrib upgrades). Not drush cache:rebuild: on a core
# major upgrade it rebuilds the router before updatedb adds the new columns.
drush sql:query "TRUNCATE TABLE cache_container"
drush -y deploy
