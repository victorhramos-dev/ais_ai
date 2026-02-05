#!/bin/bash
set -e

echo "=== AIS System - Setup ==="

if [ ! -d "src/vendor" ]; then
    echo "Installing Laravel..."
    docker run --rm -v $(pwd)/src:/app -w /app composer:latest create-project laravel/laravel . --prefer-dist --no-interaction
fi

echo "Building containers..."
docker-compose build

echo "Starting services..."
docker-compose up -d

echo "Waiting for PostgreSQL..."
sleep 5

echo "Running migrations..."
docker-compose exec app php artisan migrate

echo "=== Setup Complete ==="
echo "App: http://localhost:8000"
echo "PostgreSQL: localhost:5432"
echo "Redis: localhost:6379"
