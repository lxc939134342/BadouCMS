#!/bin/sh
set -e

cd /var/www/html

# 站点通过挂载使用宿主机文件，容器内要保证 www-data 可写，
# 安装器、插件管理和 CRUD 才能写入配置与上传目录。
mkdir -p runtime public/uploads

if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data runtime public/uploads 2>/dev/null || true
    for path in config .env .env-example public; do
        [ -e "$path" ] && chown www-data:www-data "$path" 2>/dev/null || true
    done
fi

# 完整包自带 vendor；源码部署缺少依赖时自动安装，避免进入容器手动执行。
if [ ! -f vendor/autoload.php ] && [ -f composer.json ]; then
    echo "[entrypoint] 未检测到 vendor，执行 composer install ..."
    if [ "$(id -u)" = "0" ]; then
        composer install --no-dev --prefer-dist --no-interaction
        chown -R www-data:www-data vendor 2>/dev/null || true
    else
        composer install --no-dev --prefer-dist --no-interaction
    fi
fi

exec "$@"
