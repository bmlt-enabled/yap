<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('event_status')) {
            Schema::create('event_status', function (Blueprint $table) {
                $table->bigInteger('id', true)->unique('id_unique');
                $table->string('callsid')->nullable();
                $table->integer('status')->nullable();
                $table->integer('event_id')->nullable();
                $table->timestamps();

                $table->index(['callsid', 'event_id'], 'idx_event_status_callsid_event_id');

                //$table->primary(['id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('event_status');
    }
};
