<?php

declare(strict_types=1);

namespace App\MessageHandler\Query\Issue;

use App\Entity\ErrorReference;
use App\Message\Query\Issue\ListErrorReferences;
use App\Repository\ErrorReferenceRepository;
use App\Security\AccessControl;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final class ListErrorReferencesHandler
{
    public function __construct(
        private readonly ErrorReferenceRepository $errors,
        private readonly AccessControl $access,
    ) {
    }

    /**
     * @return list<ErrorReference>
     */
    public function __invoke(ListErrorReferences $query): array
    {
        if (!$query->viewer->isInternal() || !$this->access->canSee($query->viewer, $query->issue)) {
            return [];
        }

        return $this->errors->findBy(['issue' => $query->issue], ['createdAt' => 'DESC', 'id' => 'DESC']);
    }
}
