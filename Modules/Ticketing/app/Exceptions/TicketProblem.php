<?php

declare(strict_types=1);

namespace Modules\Ticketing\Exceptions;

use Modules\Shared\Contracts\ProblemException;
use RuntimeException;

final class TicketProblem extends RuntimeException implements ProblemException
{
    /** @param array<string, mixed> $extensions */
    public function __construct(
        string $message,
        private readonly int $status = 422,
        private readonly string $type = 'ticket-validation',
        private readonly array $extensions = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('Ticket not found.', 404, 'not-found');
    }

    public static function forbidden(string $message = 'This action is not allowed for your role.'): self
    {
        return new self($message, 403, 'forbidden');
    }

    public static function closed(): self
    {
        return new self('The ticket is closed.', 409, 'ticket-closed');
    }

    public static function invalidTransition(string $message = 'This change is not allowed in the current status.'): self
    {
        return new self($message, 409, 'invalid-ticket-transition');
    }

    public static function limitReached(): self
    {
        return new self('You have too many open tickets. Close or wait for one to be resolved first.', 409, 'ticket-limit-reached');
    }

    public static function alreadyRated(): self
    {
        return new self('This ticket has already been rated.', 409, 'already-rated');
    }

    public static function notRateable(): self
    {
        return new self('Only a resolved or closed ticket can be rated.', 409, 'not-rateable');
    }

    public static function idReuse(string $type): self
    {
        return new self('This identifier was already used for different content.', 409, $type);
    }

    public function problemStatus(): int
    {
        return $this->status;
    }

    public function problemType(): string
    {
        return $this->type;
    }

    /** @return array<string, mixed> */
    public function problemExtensions(): array
    {
        return $this->extensions;
    }
}
