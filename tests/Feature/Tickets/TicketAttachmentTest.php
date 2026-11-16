<?php

namespace Tests\Feature\Tickets;

use App\Enums\RunStatus;
use App\Enums\TeamRole;
use App\Enums\TicketStage;
use App\Enums\TicketStatus;
use App\Jobs\ExecuteRun;
use App\Models\Credential;
use App\Models\Project;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\User;
use App\Runner\Agent\AgentRunner;
use App\Tickets\TicketAttachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeAgentRunner;
use Tests\TestCase;

class TicketAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Team $team;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake(TicketAttachment::DISK);

        $this->member = User::factory()->create();
        $this->team = Team::factory()->create(['slug' => 'acme']);
        $this->team->members()->attach($this->member, ['role' => TeamRole::Member->value]);

        $this->project = Project::factory()->create([
            'team_id' => $this->team->id,
            'slug' => 'shop',
            'speckit_initialized' => true,
            'default_model' => 'claude-opus-5-5',
            'default_effort' => 'high',
            'git_credential_id' => Credential::factory()->create(['team_id' => $this->team->id])->id,
            'ai_credential_id' => Credential::factory()->anthropic()->create(['team_id' => $this->team->id])->id,
        ]);
    }

    private function args(array $extra = []): array
    {
        return ['current_team' => 'acme', 'project' => 'shop', ...$extra];
    }

    private function ticket(): Ticket
    {
        return Ticket::factory()->create(['project_id' => $this->project->id, 'team_id' => $this->team->id]);
    }

    private function attach(Ticket $ticket, array $files)
    {
        return $this->actingAs($this->member)->post(
            route('projects.tickets.attachments.store', $this->args(['ticket' => $ticket->number])),
            ['attachments' => $files],
        );
    }

    public function test_files_can_be_attached_when_a_feature_is_created()
    {
        $this->actingAs($this->member)->post(route('projects.tickets.store', $this->args()), [
            'title' => 'New landing page',
            'model' => 'claude-opus-5-5',
            'effort' => 'high',
            'approval_mode' => 'manual',
            'attachments' => [
                UploadedFile::fake()->image('mockup.png', 800, 600),
                UploadedFile::fake()->create('brief.pdf', 200, 'application/pdf'),
            ],
        ])->assertSessionHasNoErrors();

        $ticket = Ticket::firstOrFail();
        $attachments = $ticket->attachments()->get();

        $this->assertSame(['mockup.png', 'brief.pdf'], $attachments->pluck('name')->all());
        $this->assertSame($this->member->id, $attachments[0]->uploaded_by);
        $this->assertTrue($attachments[0]->isImage());
        Storage::disk(TicketAttachment::DISK)->assertExists($attachments->pluck('path')->all());
        $this->assertStringStartsWith("ticket-attachments/{$ticket->id}/", $attachments[0]->path);
    }

    public function test_more_files_can_be_added_later_and_show_in_the_panel()
    {
        $ticket = $this->ticket();

        $this->attach($ticket, [UploadedFile::fake()->createWithContent('notes.md', '# Notes')])->assertSessionHasNoErrors();
        $this->attach($ticket, [
            UploadedFile::fake()->createWithContent('data.csv', "a,b\n1,2\n"),
            UploadedFile::fake()->image('flow.jpg'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(3, $ticket->attachments()->count());

        $this->actingAs($this->member)
            ->get(route('projects.show', $this->args(['ticket' => $ticket->number])))
            ->assertInertia(fn (Assert $page) => $page
                ->has('selectedTicket.attachments', 3)
                ->where('selectedTicket.attachments.0.name', 'notes.md')
                ->where('selectedTicket.attachments.0.uploaded_by', $this->member->name));
    }

    public function test_unsupported_or_oversized_files_are_refused()
    {
        $ticket = $this->ticket();

        $this->attach($ticket, [UploadedFile::fake()->create('setup.exe', 10)])->assertSessionHasErrors('attachments.0');
        $this->attach($ticket, [UploadedFile::fake()->create('huge.pdf', TicketAttachments::MAX_KILOBYTES + 1, 'application/pdf')])->assertSessionHasErrors('attachments.0');
        $this->attach($ticket, [])->assertSessionHasErrors('attachments');

        $this->assertSame(0, $ticket->attachments()->count());
    }

    public function test_a_feature_has_at_most_twenty_files()
    {
        $ticket = $this->ticket();
        TicketAttachment::factory()->count(TicketAttachments::MAX_PER_TICKET)->create(['ticket_id' => $ticket->id]);

        $this->attach($ticket, [UploadedFile::fake()->createWithContent('one-more.txt', 'x')])->assertSessionHasErrors('attachments');
    }

    public function test_names_are_cleaned_up()
    {
        $ticket = $this->ticket();

        $this->attach($ticket, [UploadedFile::fake()->createWithContent('../../etc/pass wd?.txt', 'x')])->assertSessionHasNoErrors();

        $this->assertSame('pass wd.txt', $ticket->attachments()->firstOrFail()->name);
    }

    public function test_team_members_can_download_and_outsiders_cannot()
    {
        $ticket = $this->ticket();
        $this->attach($ticket, [UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>')]);
        $attachment = $ticket->attachments()->firstOrFail();
        $url = route('projects.tickets.attachments.show', $this->args(['ticket' => $ticket->number, 'attachment' => $attachment->id]));

        $response = $this->actingAs($this->member)->get($url)->assertOk();
        // Always a download, never rendered inside the app.
        $this->assertStringContainsString('attachment; filename=page.html', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('<script>alert(1)</script>', $response->streamedContent());

        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    }

    public function test_a_file_is_only_reachable_through_its_own_ticket()
    {
        $ticket = $this->ticket();
        $other = $this->ticket();
        $attachment = TicketAttachment::factory()->create(['ticket_id' => $other->id]);

        $this->actingAs($this->member)
            ->get(route('projects.tickets.attachments.show', $this->args(['ticket' => $ticket->number, 'attachment' => $attachment->id])))
            ->assertNotFound();
    }

    public function test_removing_a_file_deletes_it_from_storage()
    {
        $ticket = $this->ticket();
        $this->attach($ticket, [UploadedFile::fake()->createWithContent('old.txt', 'x')]);
        $attachment = $ticket->attachments()->firstOrFail();

        $this->actingAs($this->member)
            ->delete(route('projects.tickets.attachments.destroy', $this->args(['ticket' => $ticket->number, 'attachment' => $attachment->id])))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $ticket->attachments()->count());
        Storage::disk(TicketAttachment::DISK)->assertMissing($attachment->path);
    }

    public function test_the_agent_gets_the_files_in_its_workspace_but_git_never_does()
    {
        $workspace = storage_path('framework/testing/attachment-workspaces');
        config(['factory.runner.workspace_path' => $workspace]);
        Process::fake(fn (PendingProcess $process) => match (true) {
            str_contains(implode(' ', (array) $process->command), 'status --porcelain') => Process::result(output: "M specs/x/spec.md\n"),
            str_contains(implode(' ', (array) $process->command), 'rev-parse HEAD') => Process::result(output: "feedbeef00\n"),
            default => Process::result(),
        });
        $agent = new FakeAgentRunner;
        $this->app->instance(AgentRunner::class, $agent);

        try {
            $ticket = $this->ticket();
            $this->attach($ticket, [
                UploadedFile::fake()->createWithContent('brief.md', '# Make it fast'),
                UploadedFile::fake()->createWithContent('brief.md', '# Second brief'),
            ]);

            $run = $this->project->runs()->create([
                'team_id' => $this->team->id,
                'ticket_id' => $ticket->id,
                'type' => TicketStage::Specify->runType(),
                'status' => RunStatus::Queued,
                'input' => [],
                'model' => 'claude-opus-5-5',
                'effort' => 'high',
                'base_branch' => 'main',
                'triggered_by' => $this->member->id,
            ]);
            $ticket->forceFill(['stage' => TicketStage::Specify, 'status' => TicketStatus::Running, 'last_run_id' => $run->id])->save();

            (new ExecuteRun($run->id))->handle();

            $this->assertSame(RunStatus::Succeeded, $run->fresh()->status, (string) $run->fresh()->error);

            $projectPath = "{$workspace}/team-{$this->team->id}/project-{$this->project->id}";
            $folder = "{$projectPath}/worktrees/ticket-{$ticket->id}/.software-factory/attachments";

            // Same names get a number instead of overwriting each other.
            $this->assertSame('# Make it fast', File::get("{$folder}/brief.md"));
            $this->assertSame('# Second brief', File::get("{$folder}/brief-2.md"));

            // The folder is in the clone's exclude file, so `git add --all` skips it.
            $this->assertStringContainsString("/.software-factory/\n", File::get("{$projectPath}/repo/.git/info/exclude"));

            $prompt = (string) $agent->invocations[0]->appendSystemPrompt;
            $this->assertStringContainsString('.software-factory/attachments/brief.md, .software-factory/attachments/brief-2.md', $prompt);
            $this->assertStringContainsString('You are running unattended', $prompt);
        } finally {
            File::deleteDirectory($workspace);
        }
    }

    public function test_runs_without_files_get_no_extra_instructions()
    {
        $this->assertNull(TicketAttachments::promptFor([]));
    }
}
