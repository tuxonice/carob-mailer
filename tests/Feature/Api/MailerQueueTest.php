<?php

namespace Tests\Feature\Api;

use App\Jobs\SendEmail;
use App\Mail\MailSent;
use App\Models\Mail;
use App\Models\User;
use App\Services\MailDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MailerQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_is_queued_after_api_call(): void
    {
        // Fake the queue to prevent actual job processing
        Bus::fake();

        Sanctum::actingAs(
            User::factory()->create(),
            ['*']
        );

        $response = $this->post(
            env('API_URL').'/mailer/send',
            [
                'from' => [
                    'name' => 'Acme Inc.',
                ],
                'to' => [
                    'name' => 'John Doe',
                    'email' => 'john.doe@example.com',
                ],
                'subject' => 'Email subject',
                'body' => [
                    'text' => 'Simplicity is the essence of happiness.',
                    'html' => '<i>Simplicity</i> is the essence of <b>happiness.</b>',
                ],
            ]
        );

        $response->assertOk();
        $this->assertEquals([
            'error' => '',
            'status' => true,
        ], $response->json());

        // Assert that a Mail record was created
        $this->assertDatabaseHas('emails', [
            'to_name' => 'John Doe',
            'to_email' => 'john.doe@example.com',
            'subject' => 'Email subject',
        ]);

        // Assert that the SendEmail job was dispatched
        Bus::assertDispatched(SendEmail::class, function ($job) {
            return $job->mail->getToEmail() === 'john.doe@example.com';
        });
    }

    public function test_email_job_processes_correctly(): void
    {
        // Create a mail record
        $mail = new Mail;
        $mail->setFromName('Test Sender')
            ->setToName('Test Recipient')
            ->setToEmail('recipient@example.com')
            ->setSubject('Test Subject')
            ->setBodyText('Test plain text body')
            ->setBodyHtml('<p>Test HTML body</p>')
            ->setAttachments('[]')
            ->save();

        // Create the job
        $job = new SendEmail($mail);

        // Mock the Mail facade
        \Illuminate\Support\Facades\Mail::fake();

        // Process the job
        $mailDeliveryService = app(MailDeliveryService::class);
        $job->handle($mailDeliveryService);

        // Assert that an email was sent
        \Illuminate\Support\Facades\Mail::assertSent(MailSent::class, function ($mailable) use ($mail) {
            return $mailable->mail->getId() === $mail->getId();
        });

        // Refresh the mail model from the database
        $mail->refresh();

        // Assert that the mail was marked as sent
        $this->assertTrue($mail->isSent());
    }
}
