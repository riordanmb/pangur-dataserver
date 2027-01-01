#!/bin/sh
# Sets up a fresh stack's databases. DESTRUCTIVE: it drops and recreates every
# zotero_* database. Run it once, inside the app container:
#   docker compose exec app /var/www/zotero/pangur/init.sh
set -e
export MYSQL_PWD="$MYSQL_PASSWORD"
sql() { mysql -h "${MYSQL_HOST:-mysql}" -u "${MYSQL_USER:-root}" "$@"; }

for db in zotero_master zotero_shard_1 zotero_shard_2 zotero_ids zotero_www; do
  sql -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db"
done

cd /var/www/zotero/misc
sql zotero_master < master.sql
sql zotero_master < coredata.sql
sql zotero_ids < ids.sql
# zotero.org's own website database is private; this has the columns the code reads
sql zotero_www < ../pangur/www.sql
for n in 1 2; do
  sql zotero_shard_$n < shard.sql
  sql zotero_shard_$n < triggers.sql
done

# One server with two shards, user 1 with library 1, and a group with library 2.
# The website account has no password that works: clients use API keys.
sql zotero_master <<SQL
INSERT INTO shardHosts (shardHostID, address, port, state, acceptNewLibraries) VALUES (1, '${MYSQL_HOST:-mysql}', 3306, 'up', 1);
INSERT INTO shards (shardID, shardHostID, db, state, items) VALUES (1, 1, 'zotero_shard_1', 'up', 0), (2, 1, 'zotero_shard_2', 'up', 0);
INSERT INTO libraries (libraryID, libraryType, shardID) VALUES (1, 'user', 1), (2, 'group', 2);
INSERT INTO users (userID, libraryID, username) VALUES (1, 1, 'admin');
INSERT INTO \`groups\` (groupID, libraryID, name, slug, type, libraryEditing, libraryReading, fileEditing, description, url, hasImage, dateAdded, dateModified, version) VALUES (1, 2, 'Shared', 'shared', 'Private', 'members', 'all', 'members', '', '', 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, 1);
INSERT INTO groupUsers (groupID, userID, role, joined, lastUpdated) VALUES (1, 1, 'owner', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO zotero_www.users (userID, username, password, role) VALUES (1, 'admin', '*', 'normal');
INSERT INTO zotero_www.users_email (userID, email) VALUES (1, 'admin@example.com');
INSERT INTO zotero_shard_1.shardLibraries (libraryID, libraryType, lastUpdated, version) VALUES (1, 'user', CURRENT_TIMESTAMP, 0);
INSERT INTO zotero_shard_2.shardLibraries (libraryID, libraryType, lastUpdated, version) VALUES (2, 'group', CURRENT_TIMESTAMP, 0);
SQL

# Item types and fields from the zotero-schema submodule
cd /var/www/zotero/admin && php schema_update
echo "The databases are ready. Create the two buckets in your S3 store if they do not exist."
