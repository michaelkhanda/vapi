<?php

namespace Tests\Feature;

use App\Models\API1Users;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

/**
 * Runs against the fixed API1 endpoint. Proves the BOLA fix on GET and PUT:
 * a valid user reads and updates only their own record; any other id returns
 * 404 with cause "notFound", never another user's data, and changes nothing.
 *
 * vAPI ships its data tables as a raw SQL dump, not Laravel migrations,
 * so this test creates the one table it needs on the in-memory SQLite DB.
 * phpunit.xml must set DB_CONNECTION=sqlite and DB_DATABASE=:memory:.
 * name/course are nullable here (NOT NULL in vapi.sql) only to keep test setup short.
 *
 * Routes from routes/api.php are mounted under the /vapi prefix
 * (RouteServiceProvider), so the endpoint is /vapi/api1/user/{id}.
 */
class Api1BolaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('a_p_i1_users', function (Blueprint $t) {
            $t->id();
            $t->string('username');
            $t->string('name')->nullable();
            $t->string('course')->nullable();
            $t->string('password');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('a_p_i1_users');
        parent::tearDown();
    }

    private function token(string $u, string $p): array
    {
        return ['Authorization-Token' => base64_encode("$u:$p")];
    }

    /** @test */
    public function a_user_can_read_their_own_record(): void
    {
        $a = API1Users::create(['username' => 'alice', 'password' => 'pw_a']);

        $this->getJson("/vapi/api1/user/{$a->id}", $this->token('alice', 'pw_a'))
             ->assertOk()
             ->assertJsonPath('id', $a->id);
    }

    /** @test */
    public function a_user_cannot_read_another_users_record(): void
    {
        $a = API1Users::create(['username' => 'alice', 'password' => 'pw_a']);
        $b = API1Users::create(['username' => 'bob', 'password' => 'pw_b']);

        // Alice authenticates with her own valid credentials, then asks for Bob's id.
        $this->getJson("/vapi/api1/user/{$b->id}", $this->token('alice', 'pw_a'))
             ->assertStatus(404)
             ->assertJsonPath('cause', 'notFound');
    }

    /** @test */
    public function a_user_can_update_their_own_record(): void
    {
        $a = API1Users::create(['username' => 'alice', 'password' => 'pw_a', 'name' => 'Alice']);

        $this->putJson("/vapi/api1/user/{$a->id}", ['name' => 'Alice Updated'], $this->token('alice', 'pw_a'))
             ->assertOk()
             ->assertJsonPath('name', 'Alice Updated');

        $this->assertDatabaseHas('a_p_i1_users', ['id' => $a->id, 'name' => 'Alice Updated']);
    }

    /** @test */
    public function a_user_cannot_update_another_users_record(): void
    {
        $a = API1Users::create(['username' => 'alice', 'password' => 'pw_a']);
        $b = API1Users::create(['username' => 'bob', 'password' => 'pw_b', 'name' => 'Bob']);

        // Alice tries to take over Bob's account by overwriting his password.
        $this->putJson("/vapi/api1/user/{$b->id}", ['password' => 'owned'], $this->token('alice', 'pw_a'))
             ->assertStatus(404)
             ->assertJsonPath('cause', 'notFound');

        // Bob's record is unchanged.
        $this->assertDatabaseHas('a_p_i1_users', ['id' => $b->id, 'password' => 'pw_b']);
    }
}
