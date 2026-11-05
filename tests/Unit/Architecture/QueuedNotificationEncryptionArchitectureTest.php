<?php

declare(strict_types=1);

use App\Notifications\ClinicOnboardingNotification;
use App\Notifications\ClinicRegistrationAccountExistsNotification;
use App\Notifications\ClinicRegistrationConfirmationNotification;
use App\Notifications\EmailChangeConfirmationNotification;
use App\Notifications\EmailChangeRequestedNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\LoginLockedNotification;
use App\Notifications\OperatorAlertNotification;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use App\Notifications\PortalRegistrationAccountExistsNotification;
use App\Notifications\PortalRegistrationConfirmationNotification;
use App\Notifications\TrialDeletionWarningNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Symfony\Component\Finder\Finder;

const QUEUED_NOTIFICATION_SENSITIVE_PROPERTY = '/token|recipient|email/i';

/**
 * @return list<ReflectionClass<object>>
 */
function queuedNotificationClasses(): array
{
    $classes = [];

    foreach (Finder::create()->files()->in(app_path('Notifications'))->depth(0)->name('*.php') as $file) {
        $class = new ReflectionClass('App\\Notifications\\'.$file->getBasename('.php'));

        if (! $class->isAbstract() && $class->implementsInterface(ShouldQueue::class)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

it('cifra na fila a notificação que leva endereço, token ou texto livre do operador', function (string $notification): void {
    expect(class_implements($notification))->toHaveKey(ShouldBeEncrypted::class);
})->with([
    InviteUserNotification::class,
    ClinicOnboardingNotification::class,
    ClinicRegistrationConfirmationNotification::class,
    PortalRegistrationConfirmationNotification::class,
    PasswordResetNotification::class,
    LoginLockedNotification::class,
    EmailChangeConfirmationNotification::class,
    EmailChangeRequestedNotification::class,
    ClinicRegistrationAccountExistsNotification::class,
    PortalRegistrationAccountExistsNotification::class,
    PasswordChangedNotification::class,
    TrialDeletionWarningNotification::class,
    OperatorAlertNotification::class,
]);

it('não deixa nenhuma notificação enfileirada com propriedade de destinatário, e-mail ou token sair sem cifra', function (): void {
    $unencrypted = [];

    foreach (queuedNotificationClasses() as $class) {
        $sensitive = array_filter(
            $class->getProperties(),
            fn (ReflectionProperty $property): bool => preg_match(QUEUED_NOTIFICATION_SENSITIVE_PROPERTY, $property->getName()) === 1,
        );

        if ($sensitive !== [] && ! $class->implementsInterface(ShouldBeEncrypted::class)) {
            $unencrypted[] = $class->getName();
        }
    }

    expect(queuedNotificationClasses())->not->toBeEmpty()
        ->and($unencrypted)->toBe([]);
});
