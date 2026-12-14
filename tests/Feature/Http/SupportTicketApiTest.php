<?php

namespace Tests\Feature\Http;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use STS\Http\Controllers\Api\v1\SupportTicketController;
use STS\Models\SupportTicket;
use STS\Models\SupportTicketAttachment;
use STS\Models\SupportTicketReply;
use STS\Models\User;
use STS\Services\SupportTicketService;
use Tests\TestCase;

class SupportTicketApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('carpoolear.support_ticket_auto_reply_user_id', null);

        if (! Schema::hasTable('support_tickets')) {
            Schema::create('support_tickets', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('user_id');
                $table->string('type');
                $table->string('source')->default('web_form');
                $table->string('subject');
                $table->string('status')->default('Open');
                $table->string('priority')->default('normal');
                $table->unsignedInteger('unread_for_user')->default(0);
                $table->unsignedInteger('unread_for_admin')->default(0);
                $table->text('internal_note_markdown')->nullable();
                $table->timestamp('last_reply_at')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->unsignedInteger('updated_by')->nullable();
                $table->unsignedInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('support_ticket_replies')) {
            Schema::create('support_ticket_replies', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('ticket_id');
                $table->unsignedInteger('user_id');
                $table->boolean('is_admin')->default(false);
                $table->text('message_markdown');
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('support_ticket_attachments')) {
            Schema::create('support_ticket_attachments', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('ticket_id')->nullable();
                $table->unsignedInteger('reply_id')->nullable();
                $table->unsignedInteger('user_id');
                $table->string('path');
                $table->string('original_name');
                $table->string('mime', 120);
                $table->unsignedInteger('size_bytes')->default(0);
                $table->timestamps();
            });
        }
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_constructor_registers_logged_middleware(): void
    {
        $controller = new SupportTicketController(
            Mockery::mock(SupportTicketService::class),
        );

        $logged = collect($controller->getMiddleware())->first(function ($entry) {
            return (is_array($entry) ? ($entry['middleware'] ?? null) : ($entry->middleware ?? null)) === 'logged';
        });

        $this->assertNotNull($logged);
    }

    public function test_support_ticket_routes_require_authentication(): void
    {
        $checks = [
            ['GET', '/api/support/tickets', []],
            ['POST', '/api/support/tickets', []],
            ['GET', '/api/support/tickets/1', []],
            ['POST', '/api/support/tickets/1/replies', ['message_markdown' => 'Hello']],
            ['POST', '/api/support/tickets/1/close', []],
        ];

        foreach ($checks as [$method, $uri, $payload]) {
            $this->json($method, $uri, $payload)
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Unauthorized.');
        }
    }

    public function test_user_creates_ticket_with_attachments_and_admin_reply_updates_unread_counters(): void
    {
        Storage::fake('local');

        $user = $this->createUser();
        $admin = $this->createUser(true);
        config()->set('carpoolear.support_ticket_auto_reply_user_id', $admin->id);

        $this->actingAs($user, 'api');
        $createResponse = $this->post('api/support/tickets', [
            'type' => 'bug_report',
            'subject' => 'App crash',
            'message_markdown' => 'Steps to reproduce',
            'attachments' => [
                UploadedFile::fake()->image('one.jpg'),
                UploadedFile::fake()->image('two.jpg'),
            ],
        ]);

        $createResponse->assertStatus(200);
        $ticketId = (int) data_get($createResponse->json(), 'data.id');
        $this->assertGreaterThan(0, $ticketId);
        $this->assertSame('Open', data_get($createResponse->json(), 'data.status'));
        $this->assertSame('normal', data_get($createResponse->json(), 'data.priority'));
        $this->assertSame(1, data_get($createResponse->json(), 'data.unread_for_user'));
        $this->assertSame(1, data_get($createResponse->json(), 'data.unread_for_admin'));

        $this->actingAs($admin, 'api');
        $this->withoutMiddleware(\STS\Http\Middleware\UserAdmin::class);
        $adminReply = $this->post("api/admin/support/tickets/{$ticketId}/replies", [
            'message_markdown' => 'We are reviewing it.',
        ]);
        $adminReply->assertStatus(200);
        $adminReply->assertJsonPath('data.status', 'Esperando respuesta');
        $adminReply->assertJsonPath('data.unread_for_user', 2);
        $adminReply->assertJsonPath('data.unread_for_admin', 0);
    }

    public function test_status_actions_and_visibility_constraints(): void
    {
        $owner = $this->createUser();
        $otherUser = $this->createUser();
        $admin = $this->createUser(true);

        $this->actingAs($owner, 'api');
        $created = $this->post('api/support/tickets', [
            'type' => 'feedback',
            'subject' => 'Nice feature',
            'message_markdown' => 'Thank you team',
        ]);
        $created->assertStatus(200);
        $ticketId = (int) data_get($created->json(), 'data.id');

        $this->actingAs($otherUser, 'api');
        $this->get("api/support/tickets/{$ticketId}")->assertStatus(404);

        $this->actingAs($admin, 'api');
        $this->withoutMiddleware(\STS\Http\Middleware\UserAdmin::class);
        $this->post("api/admin/support/tickets/{$ticketId}/resolve", [
            'message_markdown' => 'Resolved in latest release.',
        ])->assertStatus(200)->assertJsonPath('data.status', 'Resuelto');

        $this->post("api/admin/support/tickets/{$ticketId}/close", [
            'message_markdown' => 'Closing ticket.',
        ])->assertStatus(200)->assertJsonPath('data.status', 'Cerrado');

        $this->post("api/admin/support/tickets/{$ticketId}/reopen")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'En revision');
    }

    public function test_ticket_rate_limit_is_applied(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        config()->set('carpoolear.support_ticket_rate_limit_create_per_hour', 1);

        $this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Need help',
            'message_markdown' => 'First',
        ])->assertStatus(200);

        $this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Need more help',
            'message_markdown' => 'Second',
        ])->assertStatus(429);
    }

    public function test_index_lists_only_current_user_tickets_newest_first(): void
    {
        $owner = $this->createUser();
        $stranger = $this->createUser();

        $this->actingAs($owner, 'api');
        $firstId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'First ticket',
            'message_markdown' => 'Hello',
        ])->json(), 'data.id');

        $secondId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Second ticket',
            'message_markdown' => 'Follow up',
        ])->json(), 'data.id');

        $this->actingAs($stranger, 'api');
        $this->post('api/support/tickets', [
            'type' => 'feedback',
            'subject' => 'Stranger only',
            'message_markdown' => 'Private',
        ])->assertStatus(200);

        $this->actingAs($owner, 'api');
        $response = $this->getJson('api/support/tickets');
        $response->assertStatus(200)->assertJsonCount(2, 'data');
        $this->assertSame($secondId, $response->json('data.0.id'));
        $this->assertSame($firstId, $response->json('data.1.id'));
    }

    public function test_show_returns_404_for_unknown_ticket_id(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $missingId = (int) (SupportTicket::query()->max('id') ?? 0) + 99_999;

        $this->getJson("api/support/tickets/{$missingId}")
            ->assertNotFound()
            ->assertExactJson(['error' => 'Ticket not found']);
    }

    public function test_show_does_not_include_reply_user_for_ticket_owner_so_admin_identity_stays_private(): void
    {
        $owner = $this->createUser();
        $admin = $this->createUser(true);

        $this->actingAs($owner, 'api');
        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Need assistance',
            'message_markdown' => 'Hello support',
        ])->json(), 'data.id');

        $this->actingAs($admin, 'api');
        $this->withoutMiddleware(\STS\Http\Middleware\UserAdmin::class);
        $this->postJson("api/admin/support/tickets/{$ticketId}/replies", [
            'message_markdown' => 'Staff answer',
        ])->assertOk();

        $this->actingAs($owner, 'api');
        $payload = $this->getJson("api/support/tickets/{$ticketId}")->assertOk()->json('data');
        $adminReply = collect($payload['replies'])->firstWhere('is_admin', true);
        $this->assertNotNull($adminReply);
        $this->assertArrayNotHasKey('user', $adminReply);
    }

    public function test_show_returns_replies_with_nested_attachments_when_present(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Show nested',
            'message_markdown' => 'First message',
        ])->json(), 'data.id');

        $reply = SupportTicketReply::query()->where('ticket_id', $ticketId)->firstOrFail();
        SupportTicketAttachment::query()->create([
            'ticket_id' => null,
            'reply_id' => $reply->id,
            'user_id' => $user->id,
            'path' => 'support/2026/01/test.bin',
            'original_name' => 'shot.png',
            'mime' => 'image/png',
            'size_bytes' => 120,
        ]);

        $this->getJson("api/support/tickets/{$ticketId}")
            ->assertOk()
            ->assertJsonPath('data.id', $ticketId)
            ->assertJsonCount(1, 'data.replies')
            ->assertJsonCount(1, 'data.replies.0.attachments')
            ->assertJsonPath('data.replies.0.attachments.0.original_name', 'shot.png');
    }

    public function test_reply_returns_not_found_for_missing_ticket(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $missingId = (int) (SupportTicket::query()->max('id') ?? 0) + 99_999;

        $this->postJson("api/support/tickets/{$missingId}/replies", [
            'message_markdown' => 'Hello',
        ])
            ->assertNotFound()
            ->assertExactJson(['error' => 'Ticket not found']);
    }

    public function test_close_returns_not_found_for_missing_ticket(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $missingId = (int) (SupportTicket::query()->max('id') ?? 0) + 99_999;

        $this->postJson("api/support/tickets/{$missingId}/close", [])
            ->assertNotFound()
            ->assertExactJson(['error' => 'Ticket not found']);
    }

    public function test_reply_returns_422_when_ticket_is_resolved(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Needs closure test',
            'message_markdown' => 'Body',
        ])->json(), 'data.id');

        SupportTicket::query()->whereKey($ticketId)->update(['status' => 'Resuelto']);

        $this->postJson("api/support/tickets/{$ticketId}/replies", [
            'message_markdown' => 'Trying after resolve',
        ])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Ticket is closed for replies']);
    }

    public function test_reply_returns_422_when_ticket_is_closed(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Closed ticket',
            'message_markdown' => 'Body',
        ])->json(), 'data.id');

        SupportTicket::query()->whereKey($ticketId)->update(['status' => 'Cerrado']);

        $this->postJson("api/support/tickets/{$ticketId}/replies", [
            'message_markdown' => 'Trying after close',
        ])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Ticket is closed for replies']);
    }

    public function test_reply_returns_422_when_message_duplicates_existing_reply(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $duplicateBody = 'Exact same reply body as before.';
        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Duplicate reply test',
            'message_markdown' => $duplicateBody,
        ])->json(), 'data.id');

        $this->postJson("api/support/tickets/{$ticketId}/replies", [
            'message_markdown' => $duplicateBody,
        ])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'Duplicate reply']);

        $this->assertSame(1, SupportTicketReply::query()->where('ticket_id', $ticketId)->count());
    }

    public function test_create_succeeds_when_attachments_key_is_omitted(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'No attachment field',
            'message_markdown' => 'Plain text only',
        ])->assertStatus(200);
    }

    public function test_user_can_create_fuel_abuse_ticket_with_high_priority(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $response = $this->postJson('api/support/tickets', [
            'type' => 'fuel_abuse',
            'subject' => 'Combustible declarado incorrecto',
            'message_markdown' => 'El conductor declaró nafta y usa GNC',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.type', 'fuel_abuse')
            ->assertJsonPath('data.priority', 'high');
        $this->assertDatabaseHas('support_tickets', [
            'user_id' => $user->id,
            'type' => 'fuel_abuse',
            'priority' => 'high',
        ]);
    }

    public function test_create_rejects_unknown_ticket_type(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->postJson('api/support/tickets', [
            'type' => 'not_a_type',
            'subject' => 'Unknown type',
            'message_markdown' => 'Should fail',
        ])->assertStatus(422);
    }

    public function test_create_rejects_non_image_attachment_mime(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->postJson('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Bad file',
            'message_markdown' => 'See attach',
            'attachments' => [
                UploadedFile::fake()->create('notes.pdf', 12, 'application/pdf'),
            ],
        ])->assertStatus(422);
    }

    public function test_create_rejects_message_markdown_that_contains_only_support_info(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->postJson('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Device info only',
            'message_markdown' => "--- Información del dispositivo ---\nApp Version: 120\nPlatform: web",
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['message_markdown']);

        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_create_returns_existing_ticket_when_subject_and_opening_message_duplicate(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $payload = [
            'type' => 'contact',
            'subject' => 'Same title for duplicate check',
            'message_markdown' => 'Same opening description body.',
        ];

        $first = $this->postJson('api/support/tickets', $payload);
        $first->assertOk();
        $firstId = (int) data_get($first->json(), 'data.id');
        $this->assertGreaterThan(0, $firstId);

        $beforeTicketCount = SupportTicket::query()->where('user_id', $user->id)->count();

        $second = $this->postJson('api/support/tickets', $payload);
        $second->assertOk();
        $this->assertSame($firstId, (int) data_get($second->json(), 'data.id'));
        $this->assertSame($beforeTicketCount, SupportTicket::query()->where('user_id', $user->id)->count());

        $third = $this->postJson('api/support/tickets', array_merge($payload, [
            'message_markdown' => 'Different opening body.',
        ]));
        $third->assertOk();
        $this->assertNotSame($firstId, (int) data_get($third->json(), 'data.id'));
        $this->assertSame($beforeTicketCount + 1, SupportTicket::query()->where('user_id', $user->id)->count());
    }

    public function test_create_duplicate_detection_is_scoped_to_same_user(): void
    {
        $payload = [
            'type' => 'feedback',
            'subject' => 'Shared wording subject',
            'message_markdown' => 'Shared opening text.',
        ];

        $userA = $this->createUser();
        $this->actingAs($userA, 'api');
        $idA = (int) data_get($this->postJson('api/support/tickets', $payload)->json(), 'data.id');

        $userB = $this->createUser();
        $this->actingAs($userB, 'api');
        $idB = (int) data_get($this->postJson('api/support/tickets', $payload)->json(), 'data.id');

        $this->assertNotSame($idA, $idB);
    }

    public function test_create_persists_created_by_and_last_reply_at(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'feedback',
            'subject' => 'Audit fields',
            'message_markdown' => 'Hello',
        ])->json(), 'data.id');

        $ticket = SupportTicket::query()->findOrFail($ticketId);
        $this->assertSame($user->id, (int) $ticket->created_by);
        $this->assertNotNull($ticket->last_reply_at);
    }

    public function test_reply_persists_user_attachment_and_advances_ticket_status(): void
    {
        Storage::fake('local');

        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Reply with file',
            'message_markdown' => 'Initial',
        ])->json(), 'data.id');

        $beforeFiles = count(Storage::disk('local')->allFiles());

        $this->post('api/support/tickets/'.$ticketId.'/replies', [
            'message_markdown' => 'Here is a screenshot',
            'attachments' => [
                UploadedFile::fake()->image('screen.png'),
            ],
        ])->assertStatus(200);

        $this->assertGreaterThan($beforeFiles, count(Storage::disk('local')->allFiles()));

        $this->assertDatabaseHas('support_ticket_replies', [
            'ticket_id' => $ticketId,
            'user_id' => $user->id,
            'is_admin' => 0,
            'message_markdown' => 'Here is a screenshot',
        ]);

        $replyIds = SupportTicketReply::query()->where('ticket_id', $ticketId)->pluck('id');
        $this->assertGreaterThan(0, SupportTicketAttachment::query()->whereIn('reply_id', $replyIds)->count());

        $this->assertSame('En revision', SupportTicket::query()->findOrFail($ticketId)->status);
    }

    public function test_owner_cannot_close_ticket_without_message(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Close quietly',
            'message_markdown' => 'Only opening reply',
        ])->json(), 'data.id');

        $this->assertSame(1, SupportTicketReply::query()->where('ticket_id', $ticketId)->count());
        $originalStatus = SupportTicket::query()->findOrFail($ticketId)->status;

        $this->postJson("api/support/tickets/{$ticketId}/close", [])
            ->assertForbidden()
            ->assertExactJson(['error' => 'Only admins can close tickets']);

        $ticket = SupportTicket::query()->findOrFail($ticketId);
        $this->assertSame($originalStatus, $ticket->status);
        $this->assertNull($ticket->closed_by);
        $this->assertNull($ticket->closed_at);
        $this->assertSame(1, SupportTicketReply::query()->where('ticket_id', $ticketId)->count());
    }

    public function test_owner_cannot_close_ticket_with_closing_message(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Close me',
            'message_markdown' => 'Initial',
        ])->json(), 'data.id');

        $originalStatus = SupportTicket::query()->findOrFail($ticketId)->status;

        $this->postJson("api/support/tickets/{$ticketId}/close", [
            'message_markdown' => 'Thanks, closing now.',
        ])
            ->assertForbidden()
            ->assertExactJson(['error' => 'Only admins can close tickets']);

        $ticket = SupportTicket::query()->findOrFail($ticketId);
        $this->assertSame($originalStatus, $ticket->status);
        $this->assertNull($ticket->closed_by);
        $this->assertNull($ticket->closed_at);
        $this->assertDatabaseMissing('support_ticket_replies', [
            'ticket_id' => $ticketId,
            'message_markdown' => 'Thanks, closing now.',
        ]);
    }

    public function test_priority_is_assigned_by_type_and_not_by_user_input(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $reportTicket = $this->post('api/support/tickets', [
            'type' => 'report',
            'subject' => 'Bad behavior',
            'message_markdown' => 'Needs moderation',
            'priority' => 'low',
        ]);
        $reportTicket->assertStatus(200);
        $reportTicket->assertJsonPath('data.priority', 'high');

        $bugTicket = $this->post('api/support/tickets', [
            'type' => 'bug_report',
            'subject' => 'Bug found',
            'message_markdown' => 'Steps...',
            'priority' => 'high',
        ]);
        $bugTicket->assertStatus(200);
        $bugTicket->assertJsonPath('data.priority', 'normal');

        $feedbackTicket = $this->post('api/support/tickets', [
            'type' => 'feedback',
            'subject' => 'Suggestion',
            'message_markdown' => 'Could improve this',
            'priority' => 'high',
        ]);
        $feedbackTicket->assertStatus(200);
        $feedbackTicket->assertJsonPath('data.priority', 'low');

        $contactTicket = $this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'General contact',
            'message_markdown' => 'Question',
            'priority' => 'high',
        ]);
        $contactTicket->assertStatus(200);
        $contactTicket->assertJsonPath('data.priority', 'normal');
    }

    public function test_account_verification_type_is_allowed_and_forced_to_high_priority(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticket = $this->post('api/support/tickets', [
            'type' => 'account_verification',
            'subject' => 'Validacion de identidad',
            'message_markdown' => 'Necesito ayuda con mi verificacion.',
            'priority' => 'low',
        ]);

        $ticket->assertStatus(200);
        $ticket->assertJsonPath('data.type', 'account_verification');
        $ticket->assertJsonPath('data.priority', 'high');
    }

    public function test_create_accepts_up_to_six_attachments(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $files = [];
        for ($i = 0; $i < 6; $i++) {
            $files[] = UploadedFile::fake()->image("proof{$i}.jpg");
        }

        $response = $this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Six images',
            'message_markdown' => 'See attach',
            'attachments' => $files,
        ])->assertOk();

        $ticketId = (int) $response->json('data.id');
        $replyIds = SupportTicketReply::query()->where('ticket_id', $ticketId)->pluck('id');
        $this->assertSame(
            6,
            SupportTicketAttachment::query()->whereIn('reply_id', $replyIds)->count()
        );
    }

    public function test_create_rejects_more_than_six_attachments(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $files = [];
        for ($i = 0; $i < 7; $i++) {
            $files[] = UploadedFile::fake()->image("proof{$i}.jpg");
        }

        $this->withHeaders(['Accept' => 'application/json'])
            ->post('api/support/tickets', [
                'type' => 'contact',
                'subject' => 'Too many',
                'message_markdown' => 'See attach',
                'attachments' => $files,
            ])
            ->assertUnprocessable();
    }

    public function test_user_can_stream_own_ticket_attachment_image(): void
    {
        Storage::fake('local');
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'With image',
            'message_markdown' => 'See attach',
            'attachments' => [UploadedFile::fake()->image('proof.jpg')],
        ])->json(), 'data.id');

        $attachment = SupportTicketAttachment::query()
            ->whereIn('reply_id', SupportTicketReply::where('ticket_id', $ticketId)->pluck('id'))
            ->firstOrFail();
        $this->assertStringStartsWith('support_tickets/'.$ticketId.'/', $attachment->path);
        Storage::disk('local')->assertExists($attachment->path);

        $this->get('api/support/tickets/'.$ticketId.'/attachments/'.$attachment->id.'/image')
            ->assertOk();
    }

    public function test_user_cannot_stream_another_users_ticket_attachment(): void
    {
        Storage::fake('local');
        $owner = $this->createUser();
        $stranger = $this->createUser();

        $this->actingAs($owner, 'api');
        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Private',
            'message_markdown' => 'Mine',
            'attachments' => [UploadedFile::fake()->image('mine.jpg')],
        ])->json(), 'data.id');
        $attachmentId = (int) SupportTicketAttachment::query()
            ->whereIn('reply_id', SupportTicketReply::where('ticket_id', $ticketId)->pluck('id'))
            ->value('id');

        $this->actingAs($stranger, 'api');
        $this->getJson('api/support/tickets/'.$ticketId.'/attachments/'.$attachmentId.'/image')
            ->assertNotFound();
    }

    public function test_user_created_ticket_includes_opening_auto_reply_after_user_message(): void
    {
        $user = $this->createUser();
        $admin = $this->createUser(true);
        config()->set('carpoolear.support_ticket_auto_reply_user_id', $admin->id);

        $this->actingAs($user, 'api');
        $ticketId = (int) data_get($this->post('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Need help with account',
            'message_markdown' => 'My opening question',
        ])->json(), 'data.id');

        $replies = SupportTicketReply::query()
            ->where('ticket_id', $ticketId)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $replies);
        $this->assertFalse((bool) $replies[0]->is_admin);
        $this->assertSame('My opening question', $replies[0]->message_markdown);
        $this->assertTrue((bool) $replies[1]->is_admin);
        $this->assertStringContainsString('¡Hola!', $replies[1]->message_markdown);
        $this->assertSame($admin->id, (int) $replies[1]->user_id);

        $ticket = SupportTicket::query()->findOrFail($ticketId);
        $this->assertSame('Open', $ticket->status);
        $this->assertSame(1, (int) $ticket->unread_for_user);
        $this->assertSame(1, (int) $ticket->unread_for_admin);
        $this->assertTrue(
            SupportTicket::query()->adminNeedsAttention()->whereKey($ticketId)->exists(),
            'Opening auto-reply must not remove ticket from admin attention queue',
        );
    }

    public function test_duplicate_user_ticket_create_does_not_append_second_opening_auto_reply(): void
    {
        $user = $this->createUser();
        $admin = $this->createUser(true);
        config()->set('carpoolear.support_ticket_auto_reply_user_id', $admin->id);

        $payload = [
            'type' => 'contact',
            'subject' => 'Duplicate auto reply check',
            'message_markdown' => 'Same opening body',
        ];

        $this->actingAs($user, 'api');
        $firstId = (int) data_get($this->postJson('api/support/tickets', $payload)->json(), 'data.id');
        $this->assertSame(2, SupportTicketReply::query()->where('ticket_id', $firstId)->count());

        $this->postJson('api/support/tickets', $payload)->assertOk();
        $this->assertSame(2, SupportTicketReply::query()->where('ticket_id', $firstId)->count());
    }

    public function test_account_recovery_type_is_allowed_and_forced_to_high_priority(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $ticket = $this->post('api/support/tickets', [
            'type' => 'account_recovery',
            'subject' => 'Recuperacion de cuenta',
            'message_markdown' => 'Tengo una cuenta duplicada y necesito recuperar el acceso.',
            'priority' => 'low',
        ]);

        $ticket->assertStatus(200);
        $ticket->assertJsonPath('data.type', 'account_recovery');
        $ticket->assertJsonPath('data.priority', 'high');
    }

    public function test_create_persists_feedback_tab_source(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->post('api/support/tickets', [
            'type' => 'feedback',
            'subject' => 'Side tab idea',
            'message_markdown' => 'From the ayuda tab',
            'source' => 'feedback_tab',
        ])->assertOk()->assertJsonPath('data.source', 'feedback_tab');

        $this->assertSame('feedback_tab', SupportTicket::query()->latest('id')->first()->source);
    }

    public function test_create_defaults_source_to_web_form(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->post('api/support/tickets', [
            'type' => 'bug_report',
            'subject' => 'App crash',
            'message_markdown' => 'Steps to reproduce',
        ])->assertOk()->assertJsonPath('data.source', 'web_form');
    }

    public function test_create_rejects_unknown_source(): void
    {
        $user = $this->createUser();
        $this->actingAs($user, 'api');

        $this->postJson('api/support/tickets', [
            'type' => 'contact',
            'subject' => 'Hello there',
            'message_markdown' => 'Need help',
            'source' => 'email',
        ])->assertStatus(422)->assertJsonValidationErrors(['source']);
    }

    private function createUser(bool $isAdmin = false): User
    {
        $user = User::query()->create([
            'name' => 'Support Tester '.uniqid(),
            'email' => uniqid('support_', true).'@example.com',
            'password' => Hash::make('123456'),
            'active' => 1,
            'terms_and_conditions' => 1,
            'emails_notifications' => 1,
        ]);

        if ($isAdmin) {
            $user->forceFill(['is_admin' => true])->saveQuietly();

            return $user->fresh();
        }

        return $user;
    }
}
