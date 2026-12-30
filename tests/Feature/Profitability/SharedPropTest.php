<?php

declare(strict_types=1);

namespace Tests\Feature\Profitability;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Profitability\Access\AccessScope;
use App\Profitability\Access\ProfitabilityAccess;
use App\Profitability\Http\Middleware\ShareProfitabilityInertiaData;
use App\Profitability\Http\Middleware\ShareWorkPlanningInertiaData;
use App\Profitability\Models\ClientAccountManager;
use App\Profitability\Models\ProjectManager;
use App\Profitability\ProfitabilityServiceProvider;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Tests\TestCaseWithDatabase;

#[CoversClass(ShareProfitabilityInertiaData::class)]
#[CoversClass(ShareWorkPlanningInertiaData::class)]
#[UsesClass(ProfitabilityAccess::class)]
#[UsesClass(AccessScope::class)]
#[UsesClass(ProfitabilityServiceProvider::class)]
#[UsesClass(ProjectManager::class)]
#[UsesClass(ClientAccountManager::class)]
class SharedPropTest extends TestCaseWithDatabase
{
    private const string MONEY_KEY = '/(amount|cost|margin|revenue|cents)/i';

    /**
     * createUserWithRole associates the current organization of a non-owner without saving it.
     */
    private function actAs(User $user): void
    {
        $user->save();
        $this->actingAs($user);
    }

    private function billableProject(Organization $organization): Project
    {
        return Project::factory()->forOrganization($organization)->billable()->create();
    }

    private function assignProjectManager(Project $project, Member $member): void
    {
        $assignment = new ProjectManager(['project_id' => $project->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $project->organization_id;
        $assignment->save();
    }

    private function assignAccountManager(Client $client, Member $member): void
    {
        $assignment = new ClientAccountManager(['client_id' => $client->getKey(), 'member_id' => $member->getKey()]);
        $assignment->organization_id = $client->organization_id;
        $assignment->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function profitabilityProp(TestResponse $response): array
    {
        $response->assertStatus(200);
        $prop = null;
        $response->assertInertia(function (AssertableInertia $page) use (&$prop): void {
            $prop = $page->toArray()['props']['profitability'] ?? null;
        });
        $this->assertIsArray($prop);

        /** @var array<string, mixed> $prop */
        return $prop;
    }

    /**
     * @return array<string, mixed>
     */
    private function workPlanningProp(TestResponse $response): array
    {
        $response->assertStatus(200);
        $prop = null;
        $response->assertInertia(function (AssertableInertia $page) use (&$prop): void {
            $prop = $page->toArray()['props']['workPlanning'] ?? null;
        });
        $this->assertIsArray($prop);

        /** @var array<string, mixed> $prop */
        return $prop;
    }

    /**
     * Every key (at any depth) of the array that looks like money.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function moneyKeys(array $data, string $prefix = ''): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (preg_match(self::MONEY_KEY, (string) $key) === 1) {
                $found[] = $path;
            }
            if (is_array($value)) {
                $found = [...$found, ...$this->moneyKeys($value, $path)];
            }
        }

        return $found;
    }

    public function test_employee_gets_only_enabled_false(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('dashboard', [], false)));

        // Assert
        $this->assertSame(['enabled' => false], $prop);
    }

    public function test_owner_gets_flags_url_views_and_nav_label_only_on_the_dashboard(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('dashboard', [], false)));

        // Assert: no organization URL, no project block, no copy beyond the nav label
        $this->assertSame([
            'enabled' => true,
            'url' => url('profitability'),
            'views' => ['projects', 'clients', 'people', 'occupancy', 'settings'],
            'labels' => ['nav' => 'Profitability'],
        ], $prop);
    }

    public function test_owner_on_a_billable_project_page_gets_the_summary_url_and_the_full_tree_with_money_and_admin(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = $this->billableProject($data->organization);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));

        // Assert
        $organizationUrl = url('profitability/organizations/'.$data->organization->getKey());
        $this->assertTrue($prop['enabled']);
        $this->assertSame($organizationUrl, $prop['organization_url']);
        $this->assertSame([
            'summary_url' => $organizationUrl.'/projects/'.$project->getKey().'/summary',
            'assignments_url' => $organizationUrl.'/projects/'.$project->getKey().'/assignments',
            'month_review_url' => $organizationUrl.'/projects/'.$project->getKey().'/month-review',
        ], $prop['project']);
        $this->assertSame(route('profitability.projects.month_review', [
            'organization' => $data->organization->getKey(),
            'project' => $project->getKey(),
        ]), $prop['project']['month_review_url']);
        // The URL the client fetches is exactly the named summary route
        $this->assertSame(route('profitability.projects.summary', [
            'organization' => $data->organization->getKey(),
            'project' => $project->getKey(),
        ]), $prop['project']['summary_url']);

        $labels = $prop['labels'];
        $this->assertIsArray($labels);
        $this->assertSame('Profitability', $labels['nav']);
        $this->assertSame('Contract', $labels['summary']['title']);
        $this->assertSame('Hours sold', $labels['kpi']['hours_sold']);
        // Placeholders reach the client unfilled
        $this->assertSame('Since :date', $labels['summary']['since']);
        $this->assertSame('Amount sold', $labels['money']['kpi']['amount_sold']);
        $this->assertArrayHasKey('assignments', $labels);
        $this->assertArrayHasKey('occupancy', $labels);
        // The full tree mirrors the English file key by key, minus the employee groups of workPlanning
        $english = trans('profitability', [], 'en');
        $this->assertIsArray($english);
        unset($english['my_assignments'], $english['days_off'], $english['reminders']);
        $this->assertSame(array_keys($english), array_keys($labels));
    }

    public function test_owner_on_a_project_of_another_organization_gets_no_project_block(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $other = $this->createUserWithRole(Role::Owner);
        $foreignProject = $this->billableProject($other->organization);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('projects.show', ['project' => $foreignProject->getKey()], false)));

        // Assert: the base prop only, nothing about the foreign project
        $this->assertTrue($prop['enabled']);
        $this->assertArrayNotHasKey('project', $prop);
        $this->assertArrayNotHasKey('organization_url', $prop);
        $this->assertSame(['nav' => 'Profitability'], $prop['labels']);
        $this->assertStringNotContainsString($foreignProject->getKey(), (string) json_encode($prop));
    }

    public function test_no_money_key_anywhere_in_the_employee_props(): void
    {
        // Arrange: an employee on a billable project page of their own organization
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->billableProject($data->organization);
        $this->actAs($data->user);

        // Act
        $onProject = $this->profitabilityProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));
        $onDashboard = $this->profitabilityProp($this->get(route('dashboard', [], false)));

        // Assert
        $this->assertSame(['enabled' => false], $onProject);
        $this->assertSame(['enabled' => false], $onDashboard);
        $this->assertSame([], $this->moneyKeys($onProject));
        $this->assertSame([], $this->moneyKeys($onDashboard));
    }

    public function test_a_malformed_project_id_on_the_project_page_adds_no_project_block(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get('/projects/not-a-uuid'));

        // Assert
        $this->assertTrue($prop['enabled']);
        $this->assertArrayNotHasKey('project', $prop);
        $this->assertSame(['nav' => 'Profitability'], $prop['labels']);
    }

    public function test_employee_gets_work_planning_with_urls_and_two_label_groups_on_the_dashboard(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        // Act
        $response = $this->get(route('dashboard', [], false));
        $workPlanning = $this->workPlanningProp($response);
        $profitability = $this->profitabilityProp($response);

        // Assert
        $organizationUrl = url('profitability/organizations/'.$data->organization->getKey());
        $this->assertSame(['enabled', 'urls', 'nav', 'labels'], array_keys($workPlanning));
        $this->assertTrue($workPlanning['enabled']);
        $this->assertSame([
            'my_assignments' => $organizationUrl.'/me/assignments',
            'days_off' => $organizationUrl.'/me/days-off',
            'my_months' => $organizationUrl.'/me/months',
            'reminders' => $organizationUrl.'/me/reminders',
            'reminders_page' => url('notifications'),
            'reminder_emails' => url('profitability/me/reminder-emails'),
        ], $workPlanning['urls']);
        $labels = $workPlanning['labels'];
        $this->assertIsArray($labels);
        $labelKeys = array_keys($labels);
        sort($labelKeys);
        $this->assertSame(['days_off', 'my_assignments'], $labelKeys);
        $this->assertSame('My assignments', $labels['my_assignments']['title']);
        // Phase 8 invariant: no Profitability scope, nothing in the profitability prop
        $this->assertSame(['enabled' => false], $profitability);
    }

    public function test_profitability_labels_never_carry_my_assignments_or_days_off(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Owner);
        $project = $this->billableProject($data->organization);
        $this->actAs($data->user);

        // Act
        $onProject = $this->profitabilityProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));
        $onPage = $this->profitabilityProp($this->get(route('profitability', [], false)));

        // Assert: the full scope gets every Phase 9 manager group, never the employee ones
        foreach (['projects.show' => $onProject, 'profitability' => $onPage] as $page => $prop) {
            $labels = $prop['labels'];
            $this->assertIsArray($labels, $page);
            $this->assertArrayHasKey('assignments', $labels, $page);
            $this->assertArrayHasKey('occupancy', $labels, $page);
            $this->assertArrayNotHasKey('my_assignments', $labels, $page);
            $this->assertArrayNotHasKey('days_off', $labels, $page);
        }
    }

    public function test_project_manager_project_page_gets_the_assignments_url_and_both_groups(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->billableProject($data->organization);
        $this->assignProjectManager($project, $data->member);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));

        // Assert
        $projectUrl = url('profitability/organizations/'.$data->organization->getKey()).'/projects/'.$project->getKey();
        $this->assertTrue($prop['enabled']);
        $this->assertSame([
            'summary_url' => $projectUrl.'/summary',
            'assignments_url' => $projectUrl.'/assignments',
            'month_review_url' => $projectUrl.'/month-review',
        ], $prop['project']);
        $labels = $prop['labels'];
        $this->assertIsArray($labels);
        $this->assertArrayHasKey('assignments', $labels);
        $this->assertArrayHasKey('occupancy', $labels);
        $this->assertArrayNotHasKey('money', $labels);
        $this->assertArrayNotHasKey('admin', $labels);
        $this->assertArrayNotHasKey('my_assignments', $labels);
        $this->assertArrayNotHasKey('days_off', $labels);
    }

    public function test_account_manager_only_gets_no_assignments_url_and_no_occupancy_groups(): void
    {
        // Arrange: an account manager of the project's client who manages no project
        $data = $this->createUserWithRole(Role::Employee);
        $client = Client::factory()->forOrganization($data->organization)->create();
        $project = Project::factory()->forOrganization($data->organization)->forClient($client)->billable()->create();
        $this->assignAccountManager($client, $data->member);
        $this->actAs($data->user);

        // Act
        $prop = $this->profitabilityProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));

        // Assert: the summary as in Phase 8, nothing from Phase 9
        $projectUrl = url('profitability/organizations/'.$data->organization->getKey()).'/projects/'.$project->getKey();
        $this->assertTrue($prop['enabled']);
        $this->assertSame(['summary_url' => $projectUrl.'/summary'], $prop['project']);
        $labels = $prop['labels'];
        $this->assertIsArray($labels);
        $this->assertArrayHasKey('money', $labels);
        $this->assertArrayNotHasKey('assignments', $labels);
        $this->assertArrayNotHasKey('occupancy', $labels);
        $this->assertArrayNotHasKey('my_assignments', $labels);
        $this->assertArrayNotHasKey('days_off', $labels);
        $this->assertArrayNotHasKey('assignments_url', $prop['project']);
    }

    public function test_placeholder_and_user_without_organization_get_work_planning_disabled(): void
    {
        // Arrange: a placeholder member
        $placeholder = $this->createUserWithRole(Role::Placeholder);
        $this->actAs($placeholder->user);

        // Act + Assert
        $this->assertSame(['enabled' => false], $this->workPlanningProp($this->get(route('dashboard', [], false))));

        // Arrange: a user without a current organization
        $loner = User::factory()->create();
        $this->actAs($loner);

        // Act + Assert
        $this->assertSame(['enabled' => false], $this->workPlanningProp($this->get(route('dashboard', [], false))));

        // Arrange: a user whose current organization is one they are not a member of
        $other = $this->createUserWithRole(Role::Owner);
        $outsider = User::factory()->create();
        $outsider->current_team_id = $other->organization->getKey();
        $this->actAs($outsider);

        // Act + Assert
        $this->assertSame(['enabled' => false], $this->workPlanningProp($this->get(route('dashboard', [], false))));
    }

    public function test_work_planning_has_no_labels_on_other_pages(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $project = $this->billableProject($data->organization);
        $this->actAs($data->user);

        // Act
        $prop = $this->workPlanningProp($this->get(route('projects.show', ['project' => $project->getKey()], false)));

        // Assert: the URLs on every page, the copy only where it is used
        $organizationUrl = url('profitability/organizations/'.$data->organization->getKey());
        $this->assertSame([
            'enabled' => true,
            'urls' => [
                'my_assignments' => $organizationUrl.'/me/assignments',
                'days_off' => $organizationUrl.'/me/days-off',
                'my_months' => $organizationUrl.'/me/months',
                'reminders' => $organizationUrl.'/me/reminders',
                'reminders_page' => url('notifications'),
                'reminder_emails' => url('profitability/me/reminder-emails'),
            ],
            'nav' => 'Notifications',
        ], $prop);
    }

    public function test_the_notifications_page_and_the_profile_get_only_the_reminder_labels(): void
    {
        // Arrange
        $data = $this->createUserWithRole(Role::Employee);
        $this->actAs($data->user);

        foreach (['profitability.reminders', 'profile.show'] as $page) {
            // Act
            $prop = $this->workPlanningProp($this->get(route($page, [], false)));

            // Assert
            $this->assertSame(['reminders'], array_keys($prop['labels']), $page);
        }
    }

    public function test_no_money_key_in_work_planning(): void
    {
        // Arrange
        $owner = $this->createUserWithRole(Role::Owner);
        $employee = $this->createUserWithRole(Role::Employee);
        $pages = [
            'owner' => [$owner, $this->billableProject($owner->organization), true],
            'employee' => [$employee, $this->billableProject($employee->organization), false],
        ];
        $withLabels = 0;

        foreach ($pages as $who => [$data, $project, $opensProfitability]) {
            $this->actAs($data->user);
            $responses = [
                'dashboard' => $this->get(route('dashboard', [], false)),
                'projects.show' => $this->get(route('projects.show', ['project' => $project->getKey()], false)),
            ];
            if ($opensProfitability) {
                $responses['profitability'] = $this->get(route('profitability', [], false));
            }

            foreach ($responses as $page => $response) {
                // Act
                $prop = $this->workPlanningProp($response);

                // Assert
                $this->assertTrue($prop['enabled'], $who.' on '.$page);
                $this->assertSame([], $this->moneyKeys($prop), $who.' on '.$page);
                if (isset($prop['labels'])) {
                    $withLabels++;
                }
            }
        }

        // Assert: the scan is not vacuous (copy on the owner's dashboard and page, the employee's dashboard)
        $this->assertSame(3, $withLabels);
    }
}
