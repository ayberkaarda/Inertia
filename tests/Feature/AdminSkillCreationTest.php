<?php

namespace Tests\Feature;

use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Contract of the admin "create skill" endpoint.
 *
 * ------------------------------------------------------------------------
 * WHY THIS EXISTS
 * ------------------------------------------------------------------------
 * storeSkill() used to validate and insert the name alone, while
 * `skills.category` is enum('hard','soft'), NOT NULL and without a default
 * (create_skills_table). Every creation attempt from the admin panel was
 * therefore rejected by the database - the feature was broken from the form
 * down, and the form did not even collect a category.
 *
 * The fix is a real selector, not a default: `category` is the skill's TYPE
 * and an axis of its own, independent of `domain` (see App\Models\Skill), so
 * inventing a value would have written wrong data rather than no data.
 *
 * ------------------------------------------------------------------------
 * WHAT THESE TESTS PIN, AND WHY THEY ARE WRITTEN THIS WAY
 * ------------------------------------------------------------------------
 * The suite runs on sqlite (phpunit.xml), which does not enforce a MySQL
 * enum. A test that only posted and expected a 302 would have been green
 * before the fix as well, and would keep being green if someone later
 * defaulted the column to a guess. So the assertions are about the VALUE
 * that lands in the row - 'soft' stays 'soft' - and about the endpoint
 * REFUSING a request that carries no usable category, with a validation
 * error rather than a database error.
 *
 * @see \App\Http\Controllers\Admin\UserManagementController::storeSkill()
 */
class AdminSkillCreationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    // ---------------------------------------------------------------
    // Happy path -- and the value that actually lands in the row
    // ---------------------------------------------------------------

    public function test_admin_creates_a_hard_skill_with_its_category(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.skills.store'), [
                'name' => 'Rust',
                'category' => 'hard',
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        $skill = Skill::where('name', 'Rust')->first();

        $this->assertNotNull($skill, 'The skill was not created at all.');
        $this->assertSame('hard', $skill->category);
    }

    /**
     * The other enum value, and the reason this test is not redundant: it is
     * what separates "the category is passed through" from "the category is
     * hard-coded/defaulted somewhere". Both of those pass the test above.
     */
    public function test_the_chosen_category_is_stored_and_not_replaced_by_a_default(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.skills.store'), [
                'name' => 'Communication',
                'category' => 'soft',
            ])->assertSessionHasNoErrors();

        $this->assertSame('soft', Skill::where('name', 'Communication')->first()->category);
    }

    // ---------------------------------------------------------------
    // Refusals -- a validation error, never a 500
    // ---------------------------------------------------------------

    public function test_a_missing_category_is_rejected_by_validation(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.skills.store'), ['name' => 'Kotlin']);

        $response->assertSessionHasErrors('category');
        $this->assertDatabaseMissing('skills', ['name' => 'Kotlin']);
    }

    /**
     * 'frontend' is a real value of `badges.category` and of `skills.domain`,
     * which is exactly why it is the value used here: the two axes are easy
     * to confuse, and the endpoint must not accept one in place of the other.
     */
    public function test_a_category_outside_the_enum_is_rejected_by_validation(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.skills.store'), [
                'name' => 'React',
                'category' => 'frontend',
            ]);

        $response->assertSessionHasErrors('category');
        $this->assertDatabaseMissing('skills', ['name' => 'React']);
    }
}
