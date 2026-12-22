<?php

use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Spatie\FlareClient\Tests\Shared\FakeApi;
use Spatie\LaravelFlare\Enums\SpanType;
use Spatie\LaravelFlare\FlareConfig;
use Spatie\LaravelFlare\Recorders\NotificationRecorder\NotificationRecorder;

it('traces a sent notification', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectRecorders([NotificationRecorder::class => ['with_traces' => true]]),
        alwaysSampleTraces: true,
    );

    $user = (new NotificationRecorderTestUser())->forceFill(['email' => 'john@example.com']);

    $notification = new NotificationRecorderTestNotification();
    $notification->id = 'notification-id';

    $flare->tracer->startTrace();

    $user->notify($notification);

    $flare->tracer->endTrace();

    FakeApi::lastTrace()
        ->expectSpanCount(1)
        ->expectAllSpansClosed()
        ->expectSpan(0)
        ->expectName('Notification - notification-id')
        ->expectType(SpanType::Notification)
        ->expectAttributes([
            'notification.id' => 'notification-id',
            'notification.channel' => NotificationRecorderTestChannel::class,
            'notification.type' => NotificationRecorderTestNotification::class,
            'notification.to' => 'john@example.com',
        ]);
});

class NotificationRecorderTestUser extends User
{
    use Notifiable;
}

class NotificationRecorderTestNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return [NotificationRecorderTestChannel::class];
    }
}

class NotificationRecorderTestChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
    }
}
