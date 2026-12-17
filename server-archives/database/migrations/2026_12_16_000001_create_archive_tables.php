<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_server_archives_archives', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->uuid('source')->index();
            $t->string('original');
            $t->unsignedBigInteger('owner');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('egg');
            $t->string('status');
            $t->boolean('scheduled')->default(false);
            $t->boolean('protected')->default(true);
            $t->timestamp('expires_at')->nullable();
            $t->unsignedBigInteger('bytes')->default(0);
            $t->integer('format')->default(1);
            $t->timestamps();
        });
        Schema::create('ext_server_archives_artifacts', function (Blueprint $t) {
            $t->uuid('archive');
            $t->string('type', 32);
            $t->json('details');
            $t->primary(['archive', 'type']);
        });
        Schema::create('ext_server_archives_operations', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->uuid('archive')->index();
            $t->uuid('target')->nullable();
            $t->unsignedBigInteger('actor');
            $t->string('type');
            $t->string('stage');
            $t->string('status')->index();
            $t->uuid('backup')->nullable();
            $t->longText('options');
            $t->boolean('restart')->default(false);
            $t->unsignedInteger('attempts')->default(0);
            $t->string('error')->nullable();
            $t->timestamps();
        });
        Schema::create('ext_server_archives_policies', function (Blueprint $t) {
            $t->uuid('source')->primary();
            $t->unsignedBigInteger('actor');
            $t->boolean('enabled');
            $t->string('cron');
            $t->integer('keep');
            $t->integer('days');
            $t->timestamp('last_run')->nullable();
            $t->timestamp('next_run')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['policies', 'operations', 'artifacts', 'archives'] as $name) {
            Schema::dropIfExists('ext_server_archives_'.$name);
        }
    }
};
