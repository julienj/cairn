<?php

declare(strict_types=1);

namespace App\Twig\Components\Access;

use App\Entity\Team;
use App\Entity\User;
use App\Message\Query\User\SearchUsers;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * For the live components that list who holds a role somewhere, the
 * field closing the list that adds to it (`components/Access/_add.html.twig`):
 * what is typed searches the accounts of the instance and its teams, one
 * is chosen and gets a role. Every account and every team that matches
 * shows, those that cannot be chosen with the reason (`stateOf()`,
 * `teamStateOf()`), so that nobody creates one again. The component says
 * what each may be given, and grants. Needs a `users`, a `teams` and a
 * `queries`.
 */
trait AddsFromOneField
{
    /** What an account or a team may be given there: a role (`existing`), or the reason why not. */
    public const string EXISTING = 'existing';

    public const string MEMBER = 'member';

    public const string CEILING = 'ceiling';

    public const string DEACTIVATED = 'deactivated';

    /** How many accounts the search offers at once. */
    public const int SUGGESTIONS = 6;

    /** What is typed under its list to find who gets the new role, a person or a team. */
    #[LiveProp(writable: true, onUpdated: 'onSearchChanged')]
    public string $search = '';

    /** The account chosen among what was found. */
    #[LiveProp]
    public ?int $chosenId = null;

    /** The team chosen among what was found. */
    #[LiveProp]
    public ?int $chosenTeamId = null;

    #[LiveProp(writable: true)]
    public string $newRole = '';

    /** @var array{accounts: list<array{user: User, state: string}>, teams: list<array{team: Team, state: string}>, more: int}|null what `search` finds, read once per render */
    private ?array $loadedSuggestions = null;

    public function onSearchChanged(): void
    {
        $this->loadedSuggestions = null;
        $this->chosenId = null;
        $this->chosenTeamId = null;
        $this->newRole = '';
        $this->error = null;
    }

    /**
     * The accounts matching what is typed (names, company,
     * address), the one whose address it is first, each with what it may
     * be given (`stateOf()`), and how many more match. Nothing until two
     * characters are typed, nor once someone is chosen.
     *
     * @return array{accounts: list<array{user: User, state: string}>, teams: list<array{team: Team, state: string}>, more: int}
     */
    public function getSuggestions(): array
    {
        return $this->loadedSuggestions ??= $this->suggestions();
    }

    /**
     * @return array{accounts: list<array{user: User, state: string}>, teams: list<array{team: Team, state: string}>, more: int}
     */
    private function suggestions(): array
    {
        $text = trim($this->search);
        if (null !== $this->chosenId || null !== $this->chosenTeamId || mb_strlen($text) < 2) {
            return ['accounts' => [], 'teams' => [], 'more' => 0];
        }
        $page = $this->queries->ask(new SearchUsers($text));
        $found = [];
        foreach ([$this->users->loadUserByIdentifier($text), ...$page->items] as $user) {
            if (null !== $user) {
                $found[(int) $user->getId()] ??= $user;
            }
        }
        $shown = \array_slice(array_values($found), 0, self::SUGGESTIONS);

        return [
            'accounts' => array_map(fn (User $user): array => ['user' => $user, 'state' => $this->stateOf($user)], $shown),
            'teams' => array_map(
                fn (Team $team): array => ['team' => $team, 'state' => $this->teamStateOf($team)],
                array_values(array_filter($this->teams->findAllByName(), static fn (Team $team): bool => false !== mb_stripos($team->getName(), $text))),
            ),
            'more' => max(0, $page->total - \count($shown)),
        ];
    }

    /**
     * The account chosen, as long as it may still be given a role.
     */
    public function getChosen(): ?User
    {
        $chosen = null !== $this->chosenId ? $this->users->find($this->chosenId) : null;

        return null !== $chosen && self::EXISTING === $this->stateOf($chosen) ? $chosen : null;
    }

    /**
     * The team chosen, as long as it may still be given a role.
     */
    public function getChosenTeam(): ?Team
    {
        $chosen = null !== $this->chosenTeamId ? $this->teams->find($this->chosenTeamId) : null;

        return null !== $chosen && self::EXISTING === $this->teamStateOf($chosen) ? $chosen : null;
    }

    /**
     * Chooses one of the accounts found, which then gets a role.
     */
    #[LiveAction]
    public function choose(#[LiveArg] int $user): void
    {
        $this->error = null;
        $account = $this->users->find($user);
        if (null === $account || self::EXISTING !== $this->stateOf($account)) {
            return;
        }
        $this->chosenId = $user;
        $this->chosenTeamId = null;
        $this->newRole = '';
        $this->loadedSuggestions = null;
    }

    /**
     * Chooses one of the teams found, which then gets a role.
     */
    #[LiveAction]
    public function chooseTeam(#[LiveArg] int $team): void
    {
        $this->error = null;
        $this->chosenTeamId = $team;
        if (null === $this->getChosenTeam()) {
            $this->chosenTeamId = null;

            return;
        }
        $this->chosenId = null;
        $this->newRole = '';
        $this->loadedSuggestions = null;
    }

    /**
     * Back to the search, what was typed kept.
     */
    #[LiveAction]
    public function unchoose(): void
    {
        $this->error = null;
        $this->chosenId = null;
        $this->chosenTeamId = null;
        $this->newRole = '';
        $this->loadedSuggestions = null;
    }

    /**
     * What an account may be given here, one of the states above.
     */
    abstract public function stateOf(User $user): string;

    /**
     * The same for a team.
     */
    abstract public function teamStateOf(Team $team): string;
}
