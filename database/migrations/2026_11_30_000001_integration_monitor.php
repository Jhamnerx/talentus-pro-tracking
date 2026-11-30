<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitor de integraciones: la tabla `logs` pasa a guardar una fila por lote
 * enviado (con conteos), `integration_send_stats` guarda el último resultado
 * por vehículo e integración, e `integration_status` la última posición.
 */
return new class extends Migration {
    public function up()
    {
        Schema::table('logs', function (Blueprint $table) {
            $table->unsignedInteger('frames')->default(0)->after('status');
            $table->unsignedInteger('accepted')->default(0)->after('frames');
            $table->unsignedInteger('rejected')->default(0)->after('accepted');
            $table->unsignedInteger('failed')->default(0)->after('rejected');
            $table->unsignedSmallInteger('http_code')->nullable()->after('failed');
            $table->string('error', 255)->nullable()->after('http_code');
            $table->text('details')->nullable()->after('error');

            $table->index(['service_name', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('integration_send_stats', function (Blueprint $table) {
            $table->increments('id');
            // 0 = fallo del lote entero sin vehículo identificado (token, red…)
            $table->unsignedInteger('device_id');
            $table->string('integration', 32);
            $table->date('day');
            $table->unsignedInteger('sent_today')->default(0);
            $table->unsignedInteger('discarded_today')->default(0);
            $table->unsignedInteger('errors_today')->default(0);
            $table->dateTime('last_success_at')->nullable();
            $table->dateTime('last_error_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->dateTime('last_discard_at')->nullable();
            $table->string('last_discard_reason', 255)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['device_id', 'integration']);
            $table->index('integration');
        });

        Schema::table('integration_status', function (Blueprint $table) {
            $table->dateTime('last_position_at')->nullable()->after('last_at');
        });
    }

    public function down()
    {
        Schema::table('integration_status', function (Blueprint $table) {
            $table->dropColumn('last_position_at');
        });

        Schema::dropIfExists('integration_send_stats');

        Schema::table('logs', function (Blueprint $table) {
            $table->dropIndex(['service_name', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['frames', 'accepted', 'rejected', 'failed', 'http_code', 'error', 'details']);
        });
    }
};
