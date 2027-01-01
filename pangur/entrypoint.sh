#!/bin/sh
# The note cleaner the dataserver calls (HTMLCLEAN_SERVER_URL), then Apache
cd /var/www/tinymce-clean-server && node server.js &

chown -R www-data:www-data /var/www/zotero/errors /var/www/zotero/tmp

exec apache2-foreground
