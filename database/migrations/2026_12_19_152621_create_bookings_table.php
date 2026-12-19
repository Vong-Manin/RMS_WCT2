
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();

            $table->string('booking_code', 30)->unique();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('room_id')
                ->constrained('rooms')
                ->restrictOnDelete();

            $table->string('contact_name');
            $table->string('contact_email');
            $table->string('contact_phone', 20);

            $table->date('check_in');
            $table->date('check_out');

            $table->unsignedInteger('adults');
            $table->unsignedInteger('children')->default(0);
            $table->unsignedInteger('number_of_rooms')->default(1);

            $table->decimal('price_per_night', 10, 2);
            $table->decimal('total_amount', 10, 2);

            $table->text('special_request')->nullable();

            $table->string('status', 30)->default('pending');

            $table->timestamps();

            $table->index(['room_id', 'check_in', 'check_out']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
