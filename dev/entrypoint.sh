#!/bin/sh
set -e
php /opt/setup.php install
php /opt/setup.php activate
php-fpm -D
exec apachectl -D FOREGROUND
