<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Grupos de trabalho: criados no modal da própria tela de registro
 * (rota guest com throttle) — o dono pediu o cadastro na hora para o
 * usuário vincular-se a um grupo no primeiro acesso.
 */
class WorkGroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_create_a_work_group(): void
    {
        $response = $this->post(route('work-groups.store'), [
            'name' => 'Dub Squad',
        ]);

        $response->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('group.name', 'Dub Squad');

        $this->assertDatabaseHas('work_groups', ['name' => 'Dub Squad']);
    }

    public function test_group_name_is_required_and_unique(): void
    {
        WorkGroup::create(['name' => 'Dub Squad']);

        $this->post(route('work-groups.store'), ['name' => ''])
            ->assertSessionHasErrors('name');

        $this->post(route('work-groups.store'), ['name' => 'Dub Squad'])
            ->assertSessionHasErrors('name');

        $this->assertSame(1, WorkGroup::count());
    }

    public function test_user_belongs_to_its_work_group(): void
    {
        $group = WorkGroup::create(['name' => 'Studio']);
        $user = User::factory()->create(['work_group_id' => $group->id]);

        $this->assertSame($group->id, $user->workGroup->id);
    }
}
