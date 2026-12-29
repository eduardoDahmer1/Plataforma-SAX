<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BirthDateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->integer('user_type');
            $table->date('birth_date')->nullable();
            $table->timestamps();
        });
        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.com', 'user_type' => 1],
            ['id' => 2, 'name' => 'Cliente', 'email' => 'cliente@example.com', 'user_type' => 2],
            ['id' => 3, 'name' => 'Editor', 'email' => 'editor@example.com', 'user_type' => 4],
        ]);
        $this->withoutMiddleware([\App\Http\Middleware\PreventRequestsDuringMaintenance::class, \App\Http\Middleware\RecordAdminActivity::class]);
    }

    public function test_master_can_update_and_clear_customer_birth_date_and_invalid_dates_are_rejected(): void
    {
        $this->actingAs(User::findOrFail(1));
        User::withoutEvents(function () {
            $this->put(route('admin.clients.birth-date.update', 2), ['birth_date' => '1990-02-03'])->assertSessionHasNoErrors();
            $this->assertSame('1990-02-03', User::findOrFail(2)->birth_date->format('Y-m-d'));
            $this->put(route('admin.clients.birth-date.update', 2), ['birth_date' => '2099-01-01'])->assertSessionHasErrors('birth_date');
            $this->put(route('admin.clients.birth-date.update', 2), ['birth_date' => '1990-02-30'])->assertSessionHasErrors('birth_date');
            $this->assertSame('1990-02-03', User::findOrFail(2)->birth_date->format('Y-m-d'));
            $this->put(route('admin.clients.birth-date.update', 2), ['birth_date' => null])->assertSessionHasNoErrors();
            $this->assertNull(User::findOrFail(2)->birth_date);
        });
    }

    public function test_editor_cannot_change_customer_birth_date(): void
    {
        $this->actingAs(User::findOrFail(3))->put(route('admin.clients.birth-date.update', 2), ['birth_date' => '1990-02-03'])->assertRedirect();
        $this->assertNull(User::findOrFail(2)->birth_date);
    }
}
