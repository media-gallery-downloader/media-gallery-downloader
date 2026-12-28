#!/usr/bin/env bash
set -e

# Color output for better readability
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

log() {
    echo -e "${GREEN}[$(date +'%Y-%m-%d %H:%M:%S')] $1${NC}"
}

warn() {
    echo -e "${YELLOW}[$(date +'%Y-%m-%d %H:%M:%S')] WARNING: $1${NC}"
}

error() {
    echo -e "${RED}[$(date +'%Y-%m-%d %H:%M:%S')] ERROR: $1${NC}"
}

# Cleanup function
cleanup() {
    log "Gracefully shutting down..."
    
    # Stop Octane gracefully
    if pgrep -f "octane:frankenphp" > /dev/null; then
        pkill -TERM -f "octane:frankenphp" 2>/dev/null || true
    fi
    
    # Stop supervisor
    if [ ! -z "$SUPERVISOR_PID" ] && kill -0 $SUPERVISOR_PID 2>/dev/null; then
        supervisorctl -c /etc/supervisor/supervisord.conf stop all 2>/dev/null || true
        kill $SUPERVISOR_PID 2>/dev/null || true
    fi
    
    exit 0
}

# Set up signal handlers
trap cleanup SIGTERM SIGINT

# Detect environment
IS_DEV=false
if [ "$APP_ENV" = "local" ] || [ "$APP_ENV" = "development" ]; then
    IS_DEV=true
    log "Running in DEVELOPMENT mode"
else
    log "Running in PRODUCTION mode"
fi

# =============================================================================
# Storage Skeleton (idempotent)
# =============================================================================

# /app/storage is normally a bind mount, and an empty one hides the skeleton
# baked into the image. Laravel does not recreate it: without framework/views
# every artisan command fails ("Please provide a valid cache path"), so these
# must exist before the first artisan call below. mkdir -p leaves directories
# that already exist, and everything in them, as they are.
mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/framework/testing \
    storage/logs

# =============================================================================
# Environment Setup (idempotent - only runs if needed)
# =============================================================================

# Create .env file if it doesn't exist
# In production, we create a minimal .env since config comes from environment variables
# In development, we copy from .env.development for the full Laravel config
if [ ! -f .env ]; then
    if [ "$IS_DEV" = true ] && [ -f .env.development ]; then
        log "Creating .env file from development template..."
        cp .env.development .env 2>/dev/null || {
            warn "Could not copy .env.development, creating minimal .env"
            echo "APP_KEY=" > .env
        }
    elif [ "$IS_DEV" = true ] && [ -f .env.docker.example ]; then
        log "Creating .env file from docker example..."
        cp .env.docker.example .env 2>/dev/null || {
            warn "Could not copy .env.docker.example, creating minimal .env"
            echo "APP_KEY=" > .env
        }
    else
        log "Creating minimal .env file for production..."
        # Production only needs APP_KEY - everything else comes from environment variables
        echo "APP_KEY=" > .env 2>/dev/null || {
            warn "Could not create .env file - this is expected if the filesystem is read-only"
            warn "Make sure APP_KEY environment variable is set"
        }
    fi
    
    # Generate application key only for new installations
    if [ -f .env ]; then
        log "Generating application key..."
        php artisan key:generate --force
    fi
fi

# Ensure an APP_KEY is available. Production must supply a STABLE key via the
# APP_KEY environment variable so sessions (and CSRF tokens) survive image
# updates. If none is provided, fall back to an ephemeral key so the app still
# boots — but warn loudly, because it changes on every container recreate.
if [ -z "${APP_KEY:-}" ] && ! grep -qE '^APP_KEY=.+' .env 2>/dev/null; then
    warn "No APP_KEY provided via environment — generating an EPHEMERAL key."
    warn "Sessions will reset (CSRF 419) on each update. Set a stable APP_KEY in your deployment .env."
    php artisan key:generate --force 2>/dev/null || warn "Could not generate APP_KEY (read-only filesystem?). Set APP_KEY in the environment."
fi

# PHP's temp and upload directory (.docker/php.ini: sys_temp_dir, upload_tmp_dir)
mkdir -p storage/app/temp

# Create SQLite database if it doesn't exist
mkdir -p storage/app/db
if [ ! -f storage/app/db/database.sqlite ]; then
    log "Creating SQLite database..."
    touch storage/app/db/database.sqlite
    chmod 666 storage/app/db/database.sqlite
fi

# Create test database if it doesn't exist (for development/testing)
if [ ! -f storage/app/db/testing.sqlite ]; then
    log "Creating test SQLite database..."
    touch storage/app/db/testing.sqlite
    chmod 666 storage/app/db/testing.sqlite
fi

# =============================================================================
# Dependencies (development only - production has pre-built deps)
# =============================================================================

if [ "$IS_DEV" = true ]; then
    # Install PHP dependencies with dev requirements
    log "Installing PHP dependencies (with dev)..."
    composer install --no-interaction --prefer-dist
    
    # Install frontend dependencies
    log "Installing frontend dependencies..."
    deno install
    
    # Build frontend assets if needed
    if [ ! -f public/build/manifest.json ] || [ resources/js/app.js -nt public/build/manifest.json ] || [ resources/css/app.css -nt public/build/manifest.json ]; then
        log "Building frontend assets..."
        deno task build
    else
        log "Frontend assets up to date"
    fi
fi

# =============================================================================
# Laravel Setup (all commands are idempotent)
# =============================================================================

# Create the storage link (--force replaces an existing one). Relative, so it
# also resolves from the host when the app directory is bind-mounted in
# development. Without the link every media and thumbnail URL returns 404, so
# fall back to an absolute link and say so rather than failing silently.
log "Ensuring storage link exists..."
if ! php artisan storage:link --relative --force; then
    warn "Could not create a relative storage link; creating an absolute one instead"
    php artisan storage:link --force || error "Could not create the public/storage link: media and thumbnails will return 404"
fi

# Install Octane if not already installed
if [ ! -f config/octane.php ]; then
    log "Installing Laravel Octane..."
    php artisan octane:install --server=frankenphp --no-interaction
fi

# Run migrations (only runs pending migrations)
log "Running database migrations..."
php artisan migrate --force --no-interaction

# Seed only if the settings table is empty (first run)
if ! php artisan tinker --execute="echo App\Models\Setting::count();" 2>/dev/null | grep -q "^[1-9]"; then
    log "Seeding database..."
    php artisan db:seed --force --no-interaction 2>/dev/null || true
fi

# Before supervisor starts the workers: a download that ran when the container
# stopped would otherwise hold up its site.
log "Putting interrupted downloads back in line..."
php artisan downloads:recover || warn "Could not put interrupted downloads back in line"

# =============================================================================
# Optimization (production only)
# =============================================================================

if [ "$IS_DEV" = false ]; then
    log "Optimizing application for production..."
    php artisan optimize --no-interaction
fi

# =============================================================================
# Start Services
# =============================================================================

log "Starting supervisor for background services..."

# Start supervisor for queue and scheduler
supervisord -c /etc/supervisor/supervisord.conf &
SUPERVISOR_PID=$!

log "Starting FrankenPHP..."

# Set Caddy data directory
export XDG_DATA_HOME=/app/storage
export XDG_CONFIG_HOME=/app/storage

# Start FrankenPHP
exec /usr/local/bin/frankenphp run --config /app/.docker/Caddyfile
