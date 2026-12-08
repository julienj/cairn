<?php

declare(strict_types=1);

namespace App\Message\Command\Import;

/**
 * A file of an imported issue or comment, taken out of the archive to
 * `path`, which the import moves into the attachments. Its `id` is what
 * the `{{file:ID}}` tokens of the texts name. Nobody uploaded the file
 * of someone who was given no account: what it goes with names them.
 */
final readonly class ImportedFile
{
    public function __construct(
        public string $id,
        public string $path,
        public string $name,
        public ?int $uploaderId,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
