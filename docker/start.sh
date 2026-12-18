#!/bin/sh
set -e

# Render tells the container which port to listen on.
sed -ri "s/Listen [0-9]+/Listen ${PORT:-10000}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT:-10000}>/" /etc/apache2/sites-available/000-default.conf

php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan migrate --force

# Free Render instances have no cron, so run the scheduler (expire holds) in
# this container. It stops while the instance sleeps; that is fine because an
# expired hold already frees its slot, the job only tidies the row.
su -s /bin/sh www-data -c "php artisan schedule:work" &

chown -R www-data:www-data storage bootstrap/cache
exec apache2-foreground
