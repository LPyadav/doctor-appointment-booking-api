<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Http\Responses\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class ApiExceptionHandler
{
    public function __invoke(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request): bool => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->respond(
            static fn (Response $response, Throwable $exception, Request $request): Response =>
                $request->is('api', 'api/*') && $response->getStatusCode() >= 400
                    ? app(ApiResponse::class)->problem($response)
                    : $response,
        );

        $exceptions->map(
            InvalidCredentialsException::class,
            static fn (): AuthenticationException => new AuthenticationException('Invalid email or password.'),
        );

        $exceptions->map(
            DatedAvailabilityConflictException::class,
            static fn (): ConflictHttpException => new ConflictHttpException(
                'The existing schedule spans multiple windows or dates.',
            ),
        );

        $exceptions->map(
            AppointmentSlotUnavailableException::class,
            static fn (AppointmentSlotUnavailableException $exception): ConflictHttpException => new ConflictHttpException(
                'This slot is no longer available. Refresh the available slots and try again.',
                $exception,
            ),
        );

        $exceptions->map(
            AppointmentCancellationConflictException::class,
            static fn (AppointmentCancellationConflictException $exception): ConflictHttpException =>
                new ConflictHttpException($exception->getMessage(), $exception),
        );

        $exceptions->map(
            AppointmentConflictException::class,
            static fn (AppointmentConflictException $exception): ConflictHttpException =>
                new ConflictHttpException($exception->getMessage(), $exception),
        );

        $exceptions->map(
            AppointmentRescheduleConflictException::class,
            static fn (AppointmentRescheduleConflictException $exception): ConflictHttpException =>
                new ConflictHttpException($exception->getMessage(), $exception),
        );
    }
}
