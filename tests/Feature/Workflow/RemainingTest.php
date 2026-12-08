<?php

namespace Tests\Feature\Workflow;

use App\Assessment\Assessment;
use App\Assessment\Remaining;
use App\Enums\ProductRole;
use App\Models\RiskEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsProducts;
use Tests\TestCase;

/**
 * "Elements to complete" (App\Assessment\Remaining, versions.todo): everything still missing on a
 * version in one list, each line leading to the place to complete it.
 */
class RemainingTest extends TestCase
{
    use BuildsProducts, RefreshDatabase;

    public function test_the_page_lists_what_is_missing_step_by_step_with_links(): void
    {
        $owner = $this->owner();
        $version = $this->product($owner);
        RiskEntry::create(['product_version_id' => $version->id, 'position' => 0, 'threat' => 'Stolen key', 'impact' => 3]);

        $remaining = new Remaining(Assessment::for($version));
        $groups = collect($remaining->groups())->keyBy('anchor');

        $this->assertTrue($groups->has('todo-scoping'));
        $risk = collect($groups['todo-risks']['rows'])->first(fn (array $row) => str_contains($row['label'], 'Stolen key'));
        $this->assertNotNull($risk);
        $this->assertStringContainsString('likelihood', $risk['detail']);
        $this->assertStringNotContainsString('impact', $risk['detail']);
        $this->assertStringContainsString('/risks/', $risk['href']);

        // The count is what the groups to do now add up to: the review and the declaration wait.
        $now = $groups->reject(fn (array $group) => $group['later']);
        $this->assertSame($now->sum('count'), $remaining->count());
        $this->assertTrue($groups['todo-review']['later']);
        $this->assertGreaterThan(0, $remaining->count());

        $this->signIn($owner)->get(route('versions.todo', $version))
            ->assertOk()
            ->assertSee(__('todo.title'))
            ->assertSee('Stolen key')
            ->assertSee($risk['href'], false)
            ->assertSee(__('workflow.steps.scoping'));
    }

    public function test_the_sidebar_and_the_overview_lead_to_the_list_with_its_count(): void
    {
        $owner = $this->owner();
        $version = $this->product($owner);
        $count = (new Remaining(Assessment::for($version)))->count();

        $this->signIn($owner)->get(route('versions.show', $version))
            ->assertOk()
            ->assertSee(route('versions.todo', $version), false)
            ->assertSee(trans_choice('todo.count', $count, ['count' => $count]));
    }

    public function test_every_row_of_every_group_has_a_label_and_a_link(): void
    {
        $version = $this->product($this->owner());

        foreach ((new Remaining(Assessment::for($version)))->groups() as $group) {
            $this->assertNotSame([], $group['rows'], $group['key']);
            foreach ($group['rows'] as $row) {
                $this->assertNotSame('', trim($row['label']), $group['key']);
                $this->assertStringStartsWith('http', $row['href'], $group['key']);
                $this->assertGreaterThan(0, $row['count']);
            }
        }
    }

    public function test_a_reviewer_reads_the_list_and_a_stranger_gets_a_404(): void
    {
        $owner = $this->owner();
        $version = $this->product($owner);
        $reviewer = $this->member($version->product, ProductRole::Reviewer);

        $this->signIn($reviewer)->get(route('versions.todo', $version))->assertOk();
        $this->signIn($this->owner())->get(route('versions.todo', $version))->assertNotFound();
    }
}
