<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Published by `php artisan vendor:publish --tag=keycloak-migrations`: the passwords the app changed, sealed, until
// `keycloak:passwords:forward` sends them to Keycloak (keycloak-cluster ADR 0020). One row per Keycloak user.
return new class extends Migration {
    public function getConnection(): ?string
    {
        $connection = config('keycloak.migration.forward.connection');

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create(self::table(), static function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('realm');
            $table->string('keycloak_id', 36)->unique();
            $table->text('password');
            $table->dateTime('created_at', 6)->index();
            $table->unsignedInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists(self::table());
    }

    private static function table(): string
    {
        $table = config('keycloak.migration.forward.table');

        return is_string($table) && $table !== '' ? $table : 'keycloak_password_forwards';
    }
};
