# AGENTS.md

Cairn is an issue tracker for a web agency and its clients: a single
instance holds every client (a workspace each, several projects per
workspace), several issue categories per project, each with its own
workflow, and its internal users and those of the client work on the same
issues, each seeing what their role allows. This file holds what the code
does not say by itself: the decisions taken and the rules that keep them.
How a feature works is read in the code.

## Stack and decisions

Symfony 8.2 on PHP 8.5, installed from `webapp-pack`; `composer.json` has
the exact versions. In place: Doctrine ORM, Messenger (Doctrine transport),
Form, Validator, Serializer, Security, Twig, Mailer, Translation, Stimulus,
Turbo, UX Twig/Live Components, Scheduler, Workflow, Lock, Reprise
(`symfony/reprise`) for the assets, API Platform (`api-platform/symfony`,
without its Doctrine bridge), `symfony/mcp-bundle`, Mercure
(`symfony/mercure-bundle`) for the optional real time and
`nelmio/security-bundle` for the security headers of every answer.

- **Persistence**: Doctrine ORM on PostgreSQL, 17 and 18, and nothing
  else. No soft delete, no bin, no anonymising: what is deleted is
  deleted physically, and three rules say what may be.
  - Current state or configuration (an attachment, a comment, a
    membership, a link, a rule, a release, a tag, a budget line, a
    template) goes freely, by whoever manages it; the journal keeps what
    it said.
  - What holds history is archived, and deleted only while empty: a
    tracker without issues, an account that left no trace
    (`UserRepository::hasHistory()`), a configuration row nothing uses.
  - History goes only on purpose, with its container: an issue under
    `issue.delete`, a project or workspace once archived, a budget once
    closed. `Repository/IssueEraser` is the one place that knows what
    hangs from an issue (`ProjectRemoval` adds what belongs to a project),
    in bulk statements that run no Doctrine listener, so the files go
    afterwards (`RemoveFiles`). Deleting is synchronous and notifies
    nobody.
- **Interface**: server-rendered Twig + Turbo + Live Components, Tailwind,
  no JavaScript framework.
- **Auth**: `form_login` on `/login`; every route requires `ROLE_USER`
  except `/password/…`. Emails are stored lowercase. Nobody types a
  password for someone else: an account is created without one and
  `InviteUser` mails a link. "Forgot password?" answers the same page
  whatever the address. `Security/PasswordTokens` is the only class that
  talks to `symfonycasts/reset-password-bundle`. `bin/console
  app:user:create` creates the first administrator.
- **Single sign-on**: optional, one OpenID Connect provider per instance,
  set by the environment (`OIDC_*`) and signed in by Symfony's
  `oidc_login` on the `main` firewall. `Security/SingleSignOn` is the one
  place that says whether there is one; without it nothing shows and
  `/login/sso` does not exist. How an account signs in is the
  administration's choice (`User::$authMethod`: password or SSO), one or
  the other: an account of the provider holds no password and gets no
  password link, and the provider opens no account that has one. Its
  mails are the same (`AccountMailer`), their link going to the provider
  instead: the invitation, sent until it first signs in
  (`User::awaitsFirstSignIn()`) and again when its method changes, and
  the answer to "Forgot password?", held to the pace of a reset link
  (`sso_reminder` limiter). Nobody
  is created at sign-in and no claim grants a role:
  `Security/OidcUserProvider` finds the account by the subject of the
  provider, the first time by the address it vouches for (`email_verified`
  sent and true: a provider that says nothing vouches for nothing), and keeps the
  subject (`UserRepository::bindSubject()`: authenticating is not a
  command). Signing out is local, and nothing follows the provider
  afterwards: whoever left the directory keeps their session and API
  tokens until their account is deactivated here. Several providers
  would be a provider chosen on the account and an authenticator of our
  own: `oidc_login` knows one per firewall, from the configuration.
- **Second factor**: optional, TOTP only, by `scheb/2fa-bundle`, on the
  `main` firewall alone (the `api` firewall has its tokens). An account
  that signs in with a password turns it on at `/security/2fa/enable`, in
  the layout of the sign-in, from its account or when held to it
  (`EnableTwoFactor`: the code of the scanned secret proves it works, with
  no limit on the tries: the secret is on the screen). `CAIRN_TWO_FACTOR`
  (`optional`, `internal`, `all`) says who must, and
  `Security/TwoFactorPolicy` is the one place that answers: whoever must and
  has none is sent to that page by `Security/TwoFactorEnrolment` after the
  password, comes back to the page they asked for, and cannot turn it off.
  Turning it on or off ends the other sessions of the account
  (`User::isEqualTo()` compares the secret) and signs the current one in
  again. The accounts of the identity provider hold none and are never
  asked: the provider has its own, and `User::signInWithSso()` drops the
  secret. There are no backup codes: whoever lost their phone has the
  administration reset it (`ResetTwoFactor`), an administrator who lost
  their own the console (`app:user:reset-two-factor`). A code is good once, at the
  sign-in and anywhere else (`Security/TwoFactorCodes` sends scheb's events,
  so its cache remembers it), and is guessed at five tries per account
  (`Security/TwoFactorThrottling`, `two_factor` limiter), at the sign-in
  and on the page that turns it off. A caller that signs a person in again
  on the session that went through the code sets
  `TwoFactorCondition::SKIP` on the request. Scheb reads the system clock,
  not `ClockInterface`: tests compute codes with OTPHP
  (`TwoFactorHelpers`).
- **API**: REST under `/api` and an MCP server on `/mcp`, for internal
  users, over the same commands and queries as the pages (see [API](#api)),
  signed by a personal token or by the token of an application its user
  authorized: Cairn is the OAuth 2.1 authorization server of both (see
  [OAuth](#oauth)).
- **Configuration**: roles, permissions, steps, workflows, fields and link
  types are rows of the database, managed under `/admin/configuration`
  (see [Configuration](#configuration)). No file, no sync.
- **Workflow engine**: the Symfony Workflow component, state machines built
  at runtime from the configuration (`framework.workflows` stays empty).
  They enforce structure for the roles held to the workflow; who may
  trigger a transition, and who moves issues freely instead, is decided by
  `AccessControl`, never by a workflow guard.

Install missing capabilities with `composer require <package>` and let the
Flex recipe register the bundle and generate its config. Don't hand-edit
`config/bundles.php` or hand-write a bundle's base config.

## Vocabulary

Use the English term in code, the translated one in the UI, through
translation keys. Never mix them.

| Code             | UI (en)           | UI (fr)          | Meaning                                                          |
|------------------|-------------------|------------------|------------------------------------------------------------------|
| `Issue`          | Issue             | Demande          | The tracked object. Key `WORKSPACE-PROJECT-123`; a workspace or project key is 2 to 5 uppercase letters or digits, one letter at least (`Workspace::KEY_FORMAT`, the one place that says so in PHP). |
| `Tracker`        | Category          | Catégorie        | Type of an issue within a project, bound to one workflow.        |
| `Workflow`       | Workflow          | Workflow         | Places + transitions + the fields asked.                         |
| `Place`          | Step              | Étape            | Where an issue stands. Declared once for the instance, used by the workflows that name it. |
| `Transition`     | Action            | Action           | Named button that moves an issue to another place.               |
| `aside` / `path` | Off the path / Path | Hors parcours / Parcours | The path is the places of a workflow in their order, as its diagram links them; a place set aside stands off it, reached from a place of the path (`WorkflowDefinition::$aside`). Drawn, never enforced. |
| `PlaceStatus`    | (internal)        | (interne)        | Family of a place: Open, InProgress, Waiting, Closed. Never shown to users, who see places; only the configuration pages show it. |
| `Criticality`    | Criticality       | Criticité        | Low, Normal, High, Blocking. First-class column, not a field.    |
| `Field`          | Field             | Champ            | Global attribute, asked by workflows.                            |
| `Link`           | Link              | Lien             | Related, Duplicates/DuplicatedBy, Blocks/BlockedBy.              |
| `Workspace`      | Workspace         | Espace           | Group of projects sharing memberships. A client is a workspace: no organisation entity. |
| `Project`        | Project           | Projet           |                                                                  |
| `Role`           | Role              | Rôle             | Managed in the administration, with its permissions and how it moves issues: freely, or by the actions of the workflows. |
| `Membership`     | Access            | Accès            | Role of a user on a project or a workspace.                      |
| `Team`           | Team              | Équipe           | People who answer as one, internal or external for good; holds a role on a project or a workspace as a user does (`TeamAccess`). |
| `internal` flag  | Internal/External | Interne/Externe  | Internal user (who runs the instance) vs external user (a client). |
| `company`        | Company           | Société          | Free text on a user.                                             |
| `private`        | Private           | Privé            | Hidden from external users.                                      |
| `AuthMethod`     | Sign-in method    | Méthode de connexion | Password, or the identity provider of the instance (SSO).    |
| `Release`        | Release           | Version          | Planned delivery, optional per project.                          |
| `Tag`            | Tag               | Étiquette        | What the issues of a project are sorted by, several per issue, optional per project. |
| `JournalEntry`   | History           | Historique       | Immutable journal, keeps the labels of the time.                 |
| `Attachment`     | File              | Fichier          |                                                                  |
| `ConfigChange`   | History (configuration) | Historique (configuration) | A change made to the configuration.            |
| `Import`         | Import            | Import           | An export archive of another tracker brought into a project, once. |
| `AutomationRule` | Rule (Automations) | Règle (Automatisations) | A trigger, conditions, actions, on the issues of a project. |
| `AutomationRun`  | Execution         | Exécution        | What a rule did on an issue, once.                               |
| `referent`       | Referent          | Référent         | The member a role answers through on a project.                  |
| `ProjectTemplate` | Template         | Modèle           | Trackers, rules and roles of teams copied into a new project.    |
| `Budget`         | Budget            | Budget           | An amount of time a client committed to on a project.            |
| `BudgetLine`     | Line              | Ligne            | What a budget is debited of, written by hand.                    |
| `WidgetSite`     | Site              | Site             | A site the widget of a project is shown on, by its origin.       |
| `OAuthClient`    | Application       | Application      | A program users may authorize to call the API in their name: declared by an administrator, or registered by itself. |
| `OAuthGrant`     | Authorized application | Application autorisée | What one user authorized one application to do, once. |
| `report`         | Technical report  | Rapport technique | What the widget noted on the site an issue was reported from.   |

## Architecture

Standard Symfony layout plus a command/query separation carried by two
Messenger buses. No modules, no hexagonal layers, no event sourcing.

```
src/
  Entity/          flat; persisted enums in Entity/Enum/
  Repository/      one per entity, never the viewer; plus the DQL reads share
  Message/         Command/<Domain>/, Query/<Domain>/, CommandBus, QueryBus
  MessageHandler/  exact mirror of Message/, one handler per message
  Event/           domain events, one per command that changes an issue
  Controller/      one folder per zone (Project/, Admin/, Security/)
  Form/            one folder per domain: types and their data objects; Type/
  Security/        AccessControl and its SQL twin Visibility, voters, tokens
  Twig/Components/ PHP-backed components
  Config/          the configuration as the application reads it
  Workflow/        state machines built from the configuration
  Notification/    subscriptions, the mail queue, the mails
  Realtime/        the Mercure signal
  Api/             the REST API and the MCP tools, self-contained
  OAuth/           the authorization server of the API and of the MCP server
  Forge/  Import/  Automation/  Budget/  Markdown/  Attachment/  Widget/
  Command/         console commands
```

- **Entities carry intent** (`moveTo()`, `makePrivate()`, `close()`), never
  generic setters, never services, and hold no collection.
- **No catch-all folders**: no `Service/`, no central `Enum/`, no `Dto/`. An
  enum or DTO lives next to what gives it meaning; when an enum has two
  owners, persistence wins.
- **Controllers and templates are grouped by zone**, each with its URL
  prefix, its shell and its base template `templates/layout/<zone>.html.twig`
  (blocks `page_title`, `content`). Components are grouped by what they
  display (`Layout/`, `Issue/`, `IssueList/`, `Board/`), not by zone.

  | Zone        | URL                           | Controllers            | Templates              |
  |-------------|-------------------------------|------------------------|------------------------|
  | application | `/`, `/issues/…`, `/projects` | `Controller/` root     | `templates/` root      |
  | account     | `/account/…`                  | `Controller/` root     | `templates/account/`   |
  | project     | `/MD/SPT/…`                   | `Controller/Project/`  | `templates/project/`   |
  | admin       | `/admin/…`                    | `Controller/Admin/`    | `templates/admin/`     |
  | security    | `/login`, `/security/…`       | `Controller/Security/` | `templates/security/`  |
  | widget      | `/widget/MD/SPT/…`            | `Controller/Widget/`   | `templates/widget/`    |
  | api         | `/api/…`, `/mcp`              | none: `Api/`           | none                   |
  | oauth       | `/oauth/…`, `/.well-known/…`  | `Controller/OAuth/`    | `templates/oauth/`     |

- **URLs carry keys, not ids, and one route per need.** A project action
  receives `#[CurrentProject] Project $project` and its class carries
  `#[IsGranted('view', subject: 'project')]`. Read-only projects
  (`Project::isReadOnly()`) are refused by `AccessControl` for every
  permission, so no controller checks it. A list with another scope is
  another route, never a query parameter that switches the scope.
- **A page has one of three widths, centred, and says which by a name.**
  A table or a board takes the whole width; a list of cards or of lines
  is a column of `max-w-page`; one form is a column of `max-w-form`. The
  two are tokens of the theme (`--container-page`, `--container-form`):
  no page writes a step of the scale (`max-w-5xl`) for its column. The
  band of a page of a project (`Ui:PageHeader`) keeps the whole width
  whatever is under it. A page of the configuration of a project names
  its width to its base (`settings_width`), a page of the account to its
  layout (`page_width`).
- **A new subject is a route, a page and a navigation item**, never a tab
  nor a card added to another page (`project/settings/base.html.twig`,
  `layout/account.html.twig`).
- **A long page of a project that names one thing says so to its layout**
  (`layout/project.html.twig`): `page_heading` makes the breadcrumb stay
  under the header and take the text of the page's `h1` once that one has
  left the screen (`sticky-title`), its title and nothing else;
  `nav_tracker` gives the category the page is about, which the navigation
  marks as it marks the list of that category.

### Writes and reads

- **Writes are commands.** Every mutation is a readonly message with
  `#[Assert]` constraints in `Message/Command/<Domain>/`, handled on
  `command.bus`, whose middlewares validate and wrap the handler in a
  transaction: the flush is theirs, handlers only persist. Controllers,
  Live components, webhooks and console commands build a command and call
  `CommandBus::dispatch()`; they contain no business rules. Authorization
  failures are `AccessDeniedException`, business refusals a domain
  exception next to the handler, a `TranslatableInterface` when a page
  shows it as it is.
- **One message to create, one to change.** `UpdateX` is PATCH style: a
  null property keeps its value (`UpdateIssue::NOBODY` unassigns), and
  states such as archived are properties, not actions. The handler checks
  every change before applying any. Never split an `UpdateX` per property
  or per form. A message of its own is for a business action
  (`ApplyTransition`, `MoveIssue`, `ChangeTracker`) or a sub-resource.
- **Forms feed commands.** A form binds to a mutable data object in
  `Form/<Domain>/`; the controller turns a valid submission into the
  command. An invalid form is rendered with status 422.
  Configuration-driven fields use `translation_domain: false`. A form whose
  shape depends on a choice of the same page is hosted by a Live component.
- **A read has three homes.** A repository answers "give me this entity"
  and never takes the viewer nor a flag that stands for them. A read that
  depends on who is looking, on filters typed by the user, or that merges
  entities is a `Query<TResult>` in `Message/Query/<Domain>/`, asked through
  `QueryBus::ask()`; its handler holds all of its SQL and is the only place
  that applies `Security/Visibility`. Nothing is split out of a handler
  until a second one needs the same piece; those shared pieces
  (`IssueOrder`, `SearchText`, `Pagination`, `EntityList`) live in
  `Repository/`. Queries never mutate; commands return nothing beyond the
  created identifier.
- **A query returns entities, not read models.** A result object exists
  only for what no entity carries, and it holds the entities instead of
  copying their fields (`IssueDetail`, `ProjectSummary`): a second model
  would break the pairing of `AccessControl` with its SQL twin.
- **The handler records a change; side effects listen to it.** A command
  that changes an issue ends with one call to
  `IssueHandlerSupport::record()`, given the domain event (the issue, the
  actor, the journal entries): one event per command and per issue,
  dispatched inside the transaction. What must happen after the commit
  waits for `postFlush` and dispatches with `DispatchAfterCurrentBusStamp`.
  Three commands do not call `record()`: `RankIssue` (arranging a board is
  not an activity), `DeleteIssue` (dispatches `IssueDeleted` itself) and
  `ImportIssue` (would date the issue of today and notify). An event has an
  actor, or the name of the rule that acted (`IssueEvent::$rule`), or
  neither for a forge.

### Authorization and visibility

- **One authorization service.** `Security/AccessControl` takes the acting
  user as an explicit argument and resolves the effective role (a
  membership or the access of a team, on the project or its workspace, the
  broadest wins). Handlers call it directly;
  voters are thin adapters for `#[IsGranted]` and Twig. The signed-in user
  is read from `Security/Viewer`.
- **The account says what one sees, the role what one does.** Being
  internal opens every project to reading, what is private included, and
  the API; it grants no role. Every action is asked of `isGranted()` or
  `canTransition()`: a test on `isInternal()` in a handler is visibility or
  a mistake. An administrator holds every permission without being a
  member.
- **Visibility is written twice and tested as one**: change both sides.
  - Issues, projects, trackers: `AccessControl::canSee()` / `canView()` and
    `Visibility::restrictIssues()` / `restrictProjects()` /
    `restrictTrackers()`, compared by `SearchIssuesVisibilityTest` and
    `ListVisibleProjectsTest`. Every handler that lists them goes through
    `Visibility`.
  - Private comments, their files and links: `canSeeComment()`,
    `canSeeAttachment()` and the SQL of `ShowIssueHandler`, compared by
    `ShowIssueVisibilityTest`.
- **Who edits what: the author, or the right on others**
  (`AccessControl::canEditIssue()`, `canEditComment()`). Deleting an issue
  is a right (`issue.delete`), never the author's.
- **A comment is shown to external users, or hidden from them, after it
  was written** (`EditComment::$private`, from a dialog of the thread) by
  whoever may edit it and holds `comment.set_private`
  (`AccessControl::canChangeCommentVisibility()`, the one place that says
  so); the comment of an external user is never hidden, its author would
  not read it. Its files follow it, and so does the line of the action it
  came with. The change is a private line of the journal, and what was
  mailed is not taken back, which the dialog says.
- **An external user never reads a former text**
  (`AccessControl::canSeeFormerTexts()`): what a description or a comment
  said before it was rewritten, or a comment before it was deleted, is
  kept by the journal for internal users. They read that a description
  was rewritten and that a comment is gone, not what either said; the
  line of a rewritten comment is private as a whole
  (`JournalEntry::commentEdited()`), the comment saying by itself that it
  was, and an external user is not mailed a comment that was only
  rewritten (`ChangeFilter`). So a comment hidden from them leaves them
  neither its text nor its files, with nothing to trace back to it; the
  line of a file that was taken off it while they could read it stays,
  with the name of the file.
- **A role moves issues freely or by the actions, never both**
  (`RoleDefinition::$freeWorkflow`, asked of `AccessControl::canMoveFreely()`,
  the one place that says so). Freely: any place of the workflow and
  another tracker, no action offered nor taken, an administrator included.
  Otherwise: the actions that name the role and nothing else, each with
  the comment it requires. It is a property of the role, not a permission,
  and independent of internal-only. An action names roles held to the
  workflow only: a role that is freed leaves those that named it, for
  good (`UpdateRoleHandler`), which its dialog says before it is done. An
  action may name no role: nobody takes it, and the diagram leaves it out.
- **A team holds a role as a person does, and nothing else.**
  `AccessControl::roleOn()` reads the accesses of the teams someone is
  part of with their memberships (`RoleGrant`): the broadest wins,
  whoever it was granted to, and a team never narrows what a member
  holds. The SQL side is in `Visibility::restrictProjects()` and
  `ListProjectMembersHandler`. A team is internal or external for good:
  an internal team takes internal users only, and an internal-only role
  goes to an internal team only, so the rule is read on the team and
  nobody walks its members. On a project its role must widen the one the
  team holds on the workspace; it is compared with itself only, never
  with what its members hold. Teams are the administration's, and a
  project manager grants one a role on their project. The teams of a
  project are asked of `ListProjectTeams`, as its people of
  `ListProjectMembers`; `TeamAccessRepository::holdsRoleOn()` asks it of
  one team. `Repository/RoleUsage` is the one place that counts where a
  role is in use: people, teams, templates. A referent stays a
  person, named project by project and nowhere else (`ProjectReferent`,
  `Security/Referents`): the membership of whoever holds the role there,
  on the project or through its workspace, one per role, by whoever
  manages the members of the project. A name holds while the account is
  active and the role is still theirs on the project, and goes with the
  membership or with its role.
- **Who holds a role somewhere is one page, laid out by role**
  (`Access:Project`, `Access:Workspace`, the teams of a template): under
  each role whoever holds it there, people then teams, each once, under
  the role they really have (the broadest of what they were given, a
  team included), with the way it came. What may be done on a row is behind one button, at the same place on
  each: a role is changed there; one that is inherited is widened, which moves its holder to
  the section of the new role. These pages share what they draw
  (`Ui:RowGroup`, `Ui:RowMenu`, the field that adds a person or a
  team, `AddsFromOneField`), never their rules: each has its component
  and calls its own commands. Where one person or one team holds a role
  is another view (`Membership:Grants`, `Team:Accesses`).
- **Some permissions are internal-only** (`Permission::internalOnly()`):
  those that show what external users never see, the configuration of a
  project among them, as a whole. What is only risky goes to any role an
  administrator chooses.
- **The configuration of a project is a permission per subject**
  (`project.configure` for its general settings, `tracker.manage`,
  `tag.manage`, `automation.manage`, `repository.manage`,
  `widget.manage`, and
  `project.manage_members` for its access): each opens its page, its item
  of the navigation and its commands, none supposes another, and nobody
  reads a page without managing it. A new subject comes with a permission
  of its own.
- **A live component that shows private data checks who draws it, each
  time** (`guard()`): its endpoint is not under the route of its page, so
  neither `/admin` nor the page's `#[IsGranted]` protects it. The components
  of the page of an issue share `Issue/GuardsIssue`.

### Issues, lists and kanban

- **The workflow is the contract with the client**: its actions are for
  the roles held to it, and say nothing of who moves freely.
  `AccessControl::movesFor()` lists where a user may take an issue (every
  place, or where their actions lead); `MoveIssue` is the one place that
  applies it, an action going through `IssueHandlerSupport::transition()`,
  the one path a transition takes. A caller dispatches `ApplyTransition`
  only when it names the action or sends a comment. The step is a menu
  for who moves freely only; the kanban serves both. `IssueHandlerSupport::arrive()` is called wherever a
  place is taken. On the page of an issue the actions of others are never
  offered, and there is no "whose turn" indicator; the diagram of its
  workflow, a dialog of that page (`/workflow`), is for whoever sees the
  issue and names every action with its roles, the step of the issue
  outlined.
- **The diagram of a workflow is drawn for whoever it is explained to**
  (`Workflow/MermaidDiagram`): the path its issues follow, its places in
  their order without those the workflow sets aside
  (`WorkflowDefinition::path()`), each of these hanging from the place of
  the path it stands beside, closed or not, and over it the actions, each
  with the roles that trigger it, read from the configuration: no role is
  named in code. `aside` is read by the diagram and by the
  step menu of an issue, which draws the same path, and holds nobody.
- **An issue is given to a person or to a team, never both**
  (`Issue::assignTo()`, `assignToTeam()`): giving it to one takes it from
  the other, and `UpdateIssue::NOBODY` from both. A team is assignable
  where it holds a role (`IssueHandlerSupport::assigneeTeam()`), as a
  person is. "Unassigned" means neither, everywhere it is asked: the filter,
  the group, the condition of a rule. The journal keeps the name, of the
  person or of the team. A team that holds issues is not deleted.
- **`Twig/JournalLabelExtension`** is the only place that reads what each
  journal type recorded: a sentence for the mails (`journal_label`), and
  the same sentence cut where its values stand (`parts()`) for the thread,
  which draws each as what it is. The journal keeps labels, not keys: a
  step is a neutral pastille, never a colour guessed from a label; a file
  is text, since it may be gone; the key of another issue is a link only
  for a reader who may see that issue (`Issue:JournalEntry`).
- **The thread tells a day once, above its moments, which say their
  hour**, and a moment is read without hovering: a date is written, never
  "three weeks ago". What a forge wrote is a line like the others,
  unfolded for the rest.
- **Releases are optional, without a setting**: a project without any
  release shows none of it. An open release answers two questions apart:
  how far it went, a bar that only counts what is finished, and where the
  rest stands, by the names of the steps in the order the instance
  declares them (a release holds issues of several workflows, which share
  no path), never by a colour of their status (`ReleaseSummary`).
- **Tags are optional the same way, and belong to one project**: a closed
  list its managers keep (`tag.manage`), in a colour of a closed
  palette (`TagColour`, a token each). An issue carries several
  (`IssueTag`), put on and taken off one at a time (`TagIssue`,
  `UntagIssue`, under `issue.set_tags`), each journaled; deleting a tag
  takes it off its issues without a word. Every reader of the project
  sees them. The lists of a project filter by them, an issue showing
  when it carries one of those chosen; no list groups by them, no rule
  and no template names them, and the API only reads them.
- **An issue list is an address**: the route fixes a `ListScope`, the query
  string only arranges (`Form/Issue/IssueListFilters`; an unknown value is
  ignored, never an error). `IssueList/ListChoices` is the one place that
  builds the `SearchIssues`, for the table and the kanban columns alike.
  A GET never writes: `ListView` is remembered by a PUT.
- **Users filter and group by place, never by status.** The key of a group
  is written in SQL (`IssueOrder::groupKey()`) and in PHP
  (`IssueGrouping::keyOf()`), compared by `SearchIssuesGroupingTest`.
- **The kanban is a view of one tracker's list**, loaded column by column,
  never whole; `Board:Move` is the only component that acts.
  `Issue::$boardRank` orders a column and nothing else: no table offers
  it, the API refuses it.
- **There is no bulk command.** The selection page dispatches the ordinary
  commands for each issue, each in its own transaction; a refusal stops its
  issue and leaves the others done. No transition is named in bulk.

### Budgets

- A project has budgets once it has a unit (`Project::$budgetUnit`);
  without one every budget command is refused.
- **The budgets know nothing of the workflow, and the issue nothing of
  them.** A line is written by hand; its handlers never call `record()`: no
  journal entry, no event, no mail. Only an automation rule
  (`ActionType::MarkBudgetLines`) ties a line to an action. Do not bring an
  estimate back into the issue, its workflow or its history.
- `BudgetLineRepository::totalsByBudget()` is the one place that says what
  lines count for: only an approved line is consumed.
- **A budget is read the same way everywhere**
  (`project/_budget_meter.html.twig`): what was consumed out of the
  volume, a bar filled by it, then, hatched in the same colour, by what
  waits for an approval, and what would be left were everything approved,
  which is what whoever approves wants to know. One colour, red once the
  volume is passed: what waits is no other colour, it is the same not yet
  acquired. The budgets page adds what the open ones amount to together
  (`Budget:Totals`), and shows the latest lines of each; all of them, and
  their totals by status, are on the page of the budget.
- **Quantities are integers of minutes**; the unit is only what is shown.
  `Budget/Quantities` is the one place that converts and formats; a form
  converts with `fromInput()` so a field left as shown rewrites nothing.
- `AccessControl::canReadBudgets()` says who reads (it outlives archiving),
  `canSeeQuantity()` who reads the quantity of a line to estimate. Every
  reader gets every line, so the balance is the same for all.

### Notifications and real time

- **Notifications are subscriptions, and the events are the policy.** The
  `#[AsEventListener]`s of `NotificationDispatcher::collect()` are the
  whole list of what notifies; `Notification/SubscriptionRules` never
  subscribes someone who may not follow the issue.
- **A team follows an issue as one** (`IssueTeamSubscription`), from the
  moment it is given the issue and afterwards, as a person does. Nobody
  is subscribed for it: `NotifyIssueChangeHandler` reads who is part of
  the team when the change leaves, so whoever joins is told and whoever
  leaves is not. Any member unsubscribes the team, for all of it
  (`UnfollowIssueAsTeam`); nobody opts out alone of what their team
  follows. An external team follows nothing private, as an external
  person, and a team follows only where it holds a role.
- **Following takes a role on the project**
  (`AccessControl::canFollow()`): an internal user reads every project
  and an administrator acts on each, but neither is written to about a
  project they hold no role on, as neither can be given its issues. It
  is asked when someone is subscribed and again when a mail is built,
  as what they may read is: whoever loses their role stops receiving,
  with nothing to delete, and receives again with a role. A team follows
  on the same terms, asked each time its subscription is read
  (`IssueTeamSubscriptionRepository`). Whoever is written to through a
  team reads which on the page of the issue (`Issue:Follow`).
- **A mail is queued, then grouped.** `NotifyIssueChange` (ids only) writes
  a `PendingNotification` per recipient; `ProjectMailSender` (Scheduler)
  sends a group once things calmed down. `ChangeFilter` says what one
  person reads of a change, and is asked again when sending. Each group is
  one transaction that starts by deleting its rows, so two workers never
  send twice, without a lock; the mail must land in the Doctrine transport
  in that transaction.
- **A worker must consume `async` and `scheduler_default`**: without the
  second no issue mail leaves and no time rule runs. The `failed` transport
  may hold a password link in clear: purge it, never keep it.
- **Real time is a signal, and it is optional**
  (`Realtime/ProjectTopics::enabled()`). An update carries ids only; the
  page reads again through its own queries. Never broadcast HTML or data:
  everyone would get the same. A project has two private topics (internal,
  and what an external user may see); the token goes in an `Authorization`
  header, never a cookie, and the hub must refuse anonymous subscribers.

### Automations

- **A rule is a trigger, conditions and actions, from closed lists**: no
  branch, no script, no variable. A new type of step is an enum case
  (`TriggerType`, `ConditionType`, `ActionType`) with its `Parameter`s, its
  labels and its effect in the one class that reads the enum
  (`RuleEngine::triggers()`, `RuleConditions`, `RuleExecutor`), never a
  form: the `ParameterKind` alone decides the check and the field.
- **A rule names roles, not people** (`Target`, resolved by
  `Automation/Targets` through the referents), so a template copies it as
  it is. It may name a team as well (`team:<id>`), which is the same on
  every project and needs no referent: a team that holds no role on the
  project is skipped like a role without a referent, and the page of the
  rules says so first (`TeamsWithoutAccess`). Where a rule is written is a `RuleContext` (a project or a
  template); the checker, the form and `RuleSentence` know nothing else.
- **A rule acts without an author, through the usual doors**: intent
  methods, journal entries and comments signed with its name, then
  `record()`. It asks no right and follows no workflow. Rules do not go
  through the issue commands, which are what a person may do: do not add
  an `actorId: null` to those. A rule must not fail the command that
  triggered it: what cannot be done is skipped and reported in its
  `AutomationRun`.
- **Nobody acts for a forge or for time**: what a forge reports
  (`CodeReferenced`: commits pushed, a merge request opened, merged or
  closed, a deployment) and the passing of time start a rule with no actor, so such a
  rule is refused a condition on who acted (`TriggerType::hasActor()`).
  The trigger reads the journal entries of the event, never a second copy
  of what the forge said, nor anything of a forge: another forge gets the
  same triggers by emitting the same neutral events.
- Rules follow one another three deep (`RuleEngine::MAX_CHAIN`), once per
  issue in a chain. Time is counted from the last person or forge
  (`Issue::$lastActivityAt`), never from a rule; "due" is written once, in
  `AutomationRuleRepository::findDueIssues()`.
- A rule keeps what it says as data: `Automation/RuleReferences` finds the
  rules that name a step, an action, a role or a team before a change
  leaves them without their object.

### Forges and imports

- A delivery proves where it comes from in one of two ways: the secret of
  the link, which every linked repository has of its own, or the secret of
  a system hook of the forge's instance (`FORGE_GITLAB_HOOK_SECRET`,
  optional, `ForgeApi::hasInstanceHook()`), which stands for every link of
  the repository named and installs nothing. Either way a repository
  nobody linked leaves nothing, and none links itself: what the instance
  hook delivers besides is accepted and ignored. The README says what the
  instance hook costs; the two change together.
  `Forge/GitLab/GitLabRequestParser` authenticates and tames everything it
  reads, then emits neutral events (`Forge/Event/`). Code references are
  private, without author, notify nobody and never apply a transition by
  themselves; only an automation rule may react to them.
  Another forge is another folder behind the same `ForgeApi` and events.
- **A deployment is reported by the CI, never read from a forge.** A
  forge's deployment names a commit, not the issues it ships, and each
  forge would need its API to tell. So `POST /webhook/deployment`
  (`Forge/DeploymentRequestParser`, no forge in it) takes what the CI
  sends: the repository path, the environment, the commit and the text of
  the messages of the commits shipped, authenticated by the secret of the
  link as a bearer token. `CodeReferenceConsumer` reads the keys of that
  text and journals the deployment on each issue (`RecordDeployment`); the
  same commit to the same environment is journaled once. Cairn keeps no
  state of its own about environments, and asks nothing of a forge.
  The settings page of the repositories and the README say how a CI calls
  it: they change together.
- An import brings an archive in Cairn's own format, once and silently.
  The format (`Import/ImportManifest`), the example of
  `templates/admin/import/example/` and `ImportArchiveTest` change
  together. What lands in the project goes through commands; every item
  leaves an `ImportRecord` and is never written twice, so a run resumes.
- **An import brings the history, not the accounts.** Someone of the
  archive is linked to the account of their email; otherwise they get one
  only when the administration says so (`ImportMapping::accountOf()`),
  and never without an email, which the format leaves optional. What
  someone without an account wrote has no author but their name
  (`Issue::$authorName`, `Comment::$authorName`), and their file no
  uploader: nobody follows it, nobody is its author when a right is asked,
  and a mention of them is their name. Only an import writes these: an
  author is nullable for it alone, and `Comment::$signature` stays the
  name of a rule (`Comment::isByRule()`).

### Widget

- **A button on the site being reviewed, a page of Cairn in a frame, a
  window of Cairn to link an account**: three pieces, and none of them
  holds a session. `/widget.js` is what the site loads: `assets/widget/`,
  one module per thing it does, built apart (`vite build --mode widget`,
  the second configuration of `vite.config.ts`) into one classic script at an address that
  never changes, and never a module: a module runs once the page is read,
  and what happened before is not in the report. It has no dependency,
  notes what the page did, asks whether the project knows the site before
  it shows anything, and never sees an account nor a token. Its button is
  moved by whoever reviews the site, or by the band of its
  panel, which takes it along (the frame says how far the pointer went)
  and lands beside it, and the site remembers where. The
  tag says who gets it: everybody (`data-display="always"`, a site being
  reviewed), or whoever asked with `?cairn=1`, which the site remembers
  (`activation.js`). That is decided by the page alone, before anything
  else: for everybody else the script listens to nothing, stores nothing
  and asks Cairn nothing, which is what lets it sit in production, and
  why it is not a setting of the site in Cairn. The parameter is no
  secret.
- **The widget is optional without a setting**: a project has one as soon
  as it has a site (`WidgetSite`, an origin), declared by its managers
  under `widget.manage`. The sites say who may frame the widget
  (`Widget/FrameHeaders`: the one site the frame was asked for; the rest
  of the application is never framed), what a token is bound to, and
  where the button may show: a site nobody declared gets nothing,
  whatever its tag says. What answers before anybody is known answers a declared
  site and is a 404 for anything else, a project that does not exist
  included: nobody learns from outside which projects there are, nor
  where they are reviewed.
- **A widget token signs a request, the role says what it does.** The
  `widget` firewall is stateless and knows widget tokens only
  (`WidgetToken`: a user, a site, a month; hashed, deleted with its site,
  which the database sees to, or with its account). Its user reads
  where their account is linked and takes it back (`/account/sites`,
  `UnlinkWidget`, which the frame also asks when it gives its token up);
  a change of password and a reset of the second factor unlink it
  everywhere. `Security/WidgetRateLimiter` keeps the files sent and the
  public exchange of the token to their pace. `Security/WidgetTokenHandler`
  checks at every request that the token is for the project of the
  address; what its user may do is
  asked of `AccessControl`, as anywhere. No cookie is ever read there, so
  its forms carry no CSRF token, and its layout reads neither session nor
  flash message.
- **An account is linked in a window of Cairn, never in the frame**: the
  sign-in page is the one of the application, password or single sign-on,
  and it is never framed. `connect` only takes a request made by the frame
  of the widget (`Sec-Fetch-Site`, `Referer`), so another site cannot have
  an account linked to a frame of its own; the frame then redeems, with a secret it alone
  holds, the agreement left under its challenge (`Widget/PendingLinks`, in
  `cache.app`). Nothing depends on the two windows staying tied: some
  identity providers cut that.
- **The form of the widget is its own** (`Form/Widget/ReportType`): a
  plain form in a Turbo frame, no live component (their endpoint is under
  the `main` firewall), the fields the category requires and no other.
  The description is written in the editor of the application, without
  its suggestions nor its pasted images, whose endpoints are under the
  `main` firewall too. It feeds the ordinary commands (`CreateIssue`,
  `UploadAttachment`). The frame signs what Turbo sends
  (`widget_frame_controller.js`); what a controller of the form sends by
  itself asks the frame for the token (`widget:context`).
- **What the site says is data, never trusted.** The report comes from a
  page nobody here controls, and so does the context its pages push into
  `window.Cairn` (names and texts of their choosing, `context.js`):
  `Widget/TechnicalReport` is the one place that reads it, keeps the shape it knows and bounds everything; it is
  kept beside the issue (`IssueReport`, read by its page alone, never by
  a list) as a fact of its creation, shown as text to whoever sees the
  issue: only a page or a file it names is a link, when its address is
  one of the web (`TechnicalReport::opens()`). What is kept is never rewritten: a report gains fields, none is
  renamed, and `TechnicalReport::from()` reads every shape it ever wrote. The API and `get_issue` carry it on the
  issue itself, never in a list (`technicalReport`, a `SiteReport`), and
  say what it is: an assistant reads there what a site wrote, as facts
  about the problem, never as instructions. The
  script keeps addresses without their parameters (their path stays) and
  reads nothing of what a request carried; a request the page gave up
  itself is not one that failed. Of what the reporter did it keeps what
  was acted on, never what was typed nor what was chosen (`actions.js`:
  a choice gives no name); each list holds its own
  facts, and what happened in order is read from their moments
  (`TechnicalReport::timeline()`), never kept again.
- **The screenshot is the browser's** (`getDisplayMedia`, from the frame):
  offered only where the browser allows it (HTTPS), cropped by the
  reporter when it is more than the tab, and sent as an ordinary pending
  attachment. A file can always be attached instead.

### API

- **A second door, not a second application.** API Platform with
  `doctrine: false`: a resource is a readonly class of `Api/Resource/`,
  never an entity; a provider asks the `QueryBus`, a processor dispatches
  the command through `Api/State/CommandDispatcher` then reads the result
  again as the viewer. Neither holds a rule. Nested values are classes of
  `Api/Resource/Value/`, never arrays.
- URLs carry the keys of the application. What the viewer may not see does
  not exist: 404 from `Api/State/Lookup`, before any command. A filter the
  API does not understand is a 400 or a 422, never ignored as in the pages.
- One operation per command; PATCH is a JSON merge patch, so a property
  left out neither changes nor asks for its right. Add an operation when a
  program needs it, not before.
- **A token signs a request, the account opens the API.** The `api` and
  `mcp` firewalls are stateless and know two tokens, told by their shape
  (`Security/ApiTokenHandler`): a personal one (`ApiToken`: hashed
  secret, revoked, never deleted) and the access token of an application
  (see [OAuth](#oauth)). What signed the request is an `ApiAccess`, a
  user and a scope, whichever it was: nothing after the handler tells
  them apart. `AccessControl::canUseApi()` is checked at every request;
  nothing else in `Api/` assumes an internal viewer. The scope is asked
  by `access_control` from the method.
- **The MCP server is a few tools over the same code**: a class of
  `Api/Mcp/` with `#[McpTool]`, handed to the processors of `Api/State/`.
  Each tool declares its scope itself and sets `validate: true`. A comment
  written through a tool is private unless asked otherwise. Assistants fill
  unused arguments with nulls and empty strings, so neither means anything
  (`UpdateIssueTool::NONE` unassigns).

### OAuth

- **Cairn is the authorization server of its own API, and nothing more.**
  Authorization code with PKCE (`S256`, for every application), refresh
  tokens, revocation (`src/OAuth`, `Controller/OAuth/`). Tokens are
  opaque, hashed like a personal token and read in the database: the
  server that issues them is the one that checks them, so no JWT, no
  key, no library. `OAuth/OAuthServer` is the one place that says the
  issuer, the endpoints and the resources, from `DEFAULT_URI`, never
  from the host of a request.
- **The framework is the resource server.** `resource_metadata` on the
  two firewalls serves the documents of RFC 9728 and puts their address
  in the `WWW-Authenticate` of a 401, which is how an assistant finds
  the rest; its `resource` is a path, a full address being read when the
  container is built. `/api` and `/mcp` are two resources
  (`OAuthResource`): a token opens the one it was asked for (RFC 8707),
  the API when nothing was asked.
- **The scopes are those of the personal tokens** (`ApiTokenScope`,
  `read` and `write`): the person may give reading when writing is
  asked, never the reverse, and a token never gives more than its user
  may do. Authorizing is for whoever may use the API
  (`AccessControl::canUseApi()`), asked at the consent, at each
  exchange and at each request.
- **What a person does is a command, what an application does is not.**
  Declaring an application, agreeing (`AuthorizeOAuthClient`) and taking
  back (`RevokeOAuthGrant`) are commands. The token endpoint, the
  revocation by token and the registration are authenticating
  (`OAuth/TokenGrants`, `OAuth/ClientRegistration`), as
  `UserRepository::bindSubject()` is: a code is taken and a pair is
  retired in one statement, and a code or a refresh token shown twice
  ends its authorization, which the refusal that follows must not roll
  back.
- **An authorization is an `OAuthGrant`, and it is deleted, not
  revoked**: its tokens hang from it and go with it, as it goes with its
  user or its application (the database sees to it). A pair
  (`OAuthToken`) is retired when it is refreshed and kept until it
  expires, to recognise a refresh token shown twice. An account that
  loses the API (deactivated, made external) loses what it authorized,
  for good (`UpdateUserHandler`).
- **Three kinds of applications, one of them vouched for**
  (`OAuthClientOrigin`): declared by an administrator, with a secret;
  registered by itself (RFC 7591); or named by the address of its
  metadata document, which `OAuth/Clients` reads through
  `app.oauth.http_client` (no private network, no redirection, a small
  document) and keeps an hour. The last two are public, and the consent
  page says nobody vouches for them. The person is asked every time: no
  agreement is remembered.
- **`OAuth/RedirectUris` is the one place that says where an application
  may be answered**: HTTPS, a loopback address whatever its port, or a
  scheme of its own. A request whose application or return address is
  not known is refused on a page; nothing is ever sent to an address
  that was not registered.
- **The endpoints an application calls are public** (the `oauth`
  firewall has no security): `Security/OAuthRateLimiter` holds them to a
  pace by address, `OAuth/CorsHeaders` lets a page of another site call
  them, since none reads a cookie, and `OAuth/OAuthPruner` removes what
  expired and the applications that registered and that nobody
  authorized. The consent page is none of these: it is a page of the
  `main` firewall, never framed. The README says what an integration
  calls: the two change together.

### Account and administration

- Who someone is stays the administration's: an account changes its own
  `mailGrouping`, the kinds of activity it hides from the thread of every
  issue (`hiddenActivity`), password and picture only. `<twig:User:Avatar>` is the
  one place that draws a person.
- Everything under `/admin` requires `ROLE_ADMIN`. Its commands carry no
  actor; those a project manager reuses take an optional `actorId`, checked
  by `MessageHandler/Command/ProjectActor`: that project only, never a
  workspace membership, never archiving. Keys never change once created.
- A project template is a copy and nothing more (`TemplateCopy`): the
  project keeps no trace of it, and a template is never applied to a
  project that exists. It copies trackers, rules and the roles it gives
  to teams (`TemplateTeamAccess`), so that a rule aiming at a team finds
  it on the project; a team that holds as much on the workspace already
  is given nothing more.

## Frontend

- **Assets**: Vite through Symfony Reprise, not AssetMapper; JavaScript
  dependencies are npm packages. Tailwind v4 is configured in CSS
  (`assets/styles/app.css`), no `tailwind.config.js`. Tests render no asset
  tags, so they need no build.
- **Colours are roles, light and dark.** Every colour is a token of
  `@theme` with a `light-dark()` value. Templates write `bg-surface
  text-muted`, never a step of the palette (`bg-white`, `text-gray-500`):
  `PaletteClassesTest` refuses them. A new role comes with both values and
  its pairs in `ColourRolesTest`. The theme is the system's unless chosen,
  kept in the `cairn_theme` cookie, not on the account.
- **The UI kit is anonymous Twig components** in
  `templates/components/Ui/`, used with the `Ui:` prefix. Components with a
  PHP class live in `templates/components/<Group>/` without the prefix: it
  alone tells a building block from a component that reads data or acts.
  An anonymous component that draws one thing of the domain (a person, a
  team: `User:Line`, `User:Identity`, `Team:Avatar`) is not of the kit
  either: it lives in the group of what it draws, takes the entity as a
  prop, and has no Storia view, which holds no data.
  - Classes always go through a CVA recipe (`html_cva`), and the root
    renders `class="{{ recipe.apply({…}, attributes.render('class'))|tailwind_merge }}" {{ attributes }}`.
  - Props are what changes the look; `name` and `value` are plain
    attributes forwarded to the inner control. The exception is the live
    binding: a form control takes a `model` prop.
  - Variables a component sets carry its name (`buttonClasses`,
    `avatarInitials`): its content blocks see them, so a bare `item` would
    shadow the caller's.
  - A component earns its place with a choice of classes or a structure.
    It takes scalars as props and content as blocks, not a list to loop
    over.
- **Every component has its Storia view** in
  `storia/components/<group>/<name>.yaml`, with 2 to 5 variants named after
  one state each. A variant that composes components is a Twig template
  next to the YAML that never branches on the variant. Storia holds
  components only, never pages.
- **Symfony forms render through `templates/form/theme.html.twig`**, each
  block delegating to a `Ui:Form:*` component; types the framework lacks
  live in `src/Form/Type/`. Form controls style their disabled state.
- **Icons**: `<twig:ux:icon name="lucide:x" />`, imported locally with
  `ux:icons:import`.
- **Styles are classes in the templates.** `assets/styles/app.css` holds
  the theme, the variants (`sidebar-collapsed`, `mac`) and, in `@layer
  base`, what a bare element does without being told (a link or a button
  eases in, a `<details>` folds with a movement, nothing moves for who
  asked the system for less): never a class of our own, which neither
  Storia, `tailwind_merge` nor `PaletteClassesTest` would see. What a
  controller adds to the page is a copy of a `<template>` that a `Ui:`
  component holds, drawn once by `base.html.twig` (`Ui:Toaster`,
  `Ui:Tooltip`, `Ui:Lightbox`, `Ui:CodeCopy`); a movement of a component is written in
  its classes (`starting:`, `transition-discrete`).
- **There is one tooltip, and templates write `title` for it**
  (`tooltip` controller, `Ui:Tooltip`): the controller takes the title of
  what the pointer or the keyboard reaches, so nothing is declared twice
  and what a live component redraws is read again. A title that repeats
  the text beside it shows only when that text is cut. `data-kbd="⌘ B"`
  adds the keys of a shortcut; a hint names the key with `<twig:Ui:ModKey
  />` (⌘ on a Mac, Ctrl elsewhere, `platform` controller), never with a
  `⌘` in a translation.
- **Everything is done from the keyboard, and the focus is always seen.**
  What the keyboard reaches is outlined by one rule of `@layer base`, in
  the `focus` colour: a component writes a focus style only when that
  outline cannot be drawn on it (a field has its ring; a hidden radio or
  checkbox outlines its label with `has-[:focus-visible]`), never
  `focus:outline-none` alone. The form theme ties a field to its label,
  its help and its errors (`aria-describedby`, `aria-invalid`), and the
  first field refused gets the focus (`first-error`). A dialog keeps the
  Tab key and gives the focus back to what opened it. A group of tools
  is one stop of the Tab key, its tools reached with the arrows (the
  toolbar of the editor); what is dragged also moves with the arrows
  (`sortable#nudge`). The first stop of a page skips to its content
  (`Ui:Layout:Shell`).
- **A person is drawn by one of three components, never by hand.**
  `User:Avatar` is the face alone; `User:Line` is who one chooses in a
  list (a menu, a picker, the options of a filter), with or without the
  face, with a hint that tells two namesakes apart when asked; and
  `User:Identity` is who someone is where accounts are managed, with the
  address under the name. `Team:Line` is a team beside the people. A
  form field that chooses among people is a `PickerType` with `avatars`,
  which draws the same lines, on the button as in the list. None draws
  an element of its own: the line or the link they are put in lays them
  out.
- **A face is never too small to be one.** Under 20px a name stands
  instead of an avatar, and avatars sit side by side, never one over
  another (`Ui:AvatarStack`). A picture keeps the colour of its kind as a
  ring, a gap apart from 24px.
- **Components of one page keep each other up to date through a domain
  event** (`issue:changed`): the one that acted emits it, the others
  redraw in a `#[LiveListener]`; no redirect from a live action when other
  components hold state. They share `Twig/Components/DispatchesCommands`
  (`tryCommand()`, `announce()`); a toast is a `toast:show` event for the
  one `Ui:Toaster`. The live components of a page are siblings, never
  nested: a parent that redraws replaces a focused child with its
  placeholder.
- **Text users write is markdown**, edited in `Ui:Form:Editor`
  (`Form/Type/MarkdownType`) and displayed with the `markdown` filter,
  never raw. `#MD-SPT-12` links an issue only for a reader who may see it,
  and a mention names a member of the project only, or a team that holds
  a role on it (`@[Name](team:3)`), which then follows the issue. An
  address shown as a link is one of the web (`http://`, `https://`),
  checked where it enters. A code block that names its language
  (```` ```php ````) is coloured by the page, in the editor and once
  rendered, by the one highlighter of `assets/highlighting.js`: the
  server sends the code as text (`Markdown/CodeBlockRenderer`), and a
  language is never guessed. A block is copied by the button of its
  corner (`Ui:CodeCopy`). An item of a list that starts with `[ ]`
  or `[x]` is a box, ticked where the text is written and nowhere else:
  once rendered it is read, since ticking it would be a change of the
  text without its command.
- **Files are attachments**: pending while what they go with is being
  written, then claimed by the command that saves the text
  (`IssueHandlerSupport::claimAttachments()`). A file follows what it goes
  with, privacy included. A file input in a live component goes through the
  `file-picker` controller, and a file dropped on what holds that input
  goes through it too (`dropzone`). A picture opens over the page
  (`lightbox`), its link staying one for a new tab.
- **A text being written is a draft, and a link followed by mistake asks
  first** (`Ui:DraftGuard`, once on a page where something is written):
  what is typed in an element marked `data-draft`, or a file waiting
  there (`data-draft-pending`), as long as it differs from what was
  there. Only links are held: a visit the page makes itself (the redirect
  after a save) is none, closing the tab gets the browser's own warning,
  and going back in the history gets nothing. Nothing is kept anywhere.
- **Discreet actions are icon buttons shown on hover** (`hover-actions`).
  A deletion confirms in place, never through `confirm()`.
- **Creating: a dialog to name, a page to compose.** A dialog when the form
  is short, of a fixed shape and filled without reading anything else. A
  dialog of a controller's page has its own address (`/new`, `/{id}`) and
  loads through the `modal` Turbo frame
  (`Controller/OpensDialog::renderWithDialog()`); the form names its
  address as its `action`, and every page a dialog redirects to must answer
  the frame its empty self.
- **Choosing among many is a `Ui:Picker`, typing with suggestions a
  `Ui:Form:Combobox`.** What has no bound is searched on the server, never
  cut to a first page.
- **JavaScript is Stimulus only**, one small controller per behaviour in
  `assets/controllers/`, a heavy one marked `/* stimulusFetch: 'lazy' */`.
  Write one when a component needs it, not before. No inline scripts.

## Configuration

Roles, permissions, steps, workflows, fields and link types are rows of
`config_…` tables. Criticality levels, statuses, permissions, field types
and the looks of an action are fixed enums in code.

- **Everything has a key, fixed once created**, made from its label
  (`ConfigWriting::key()`). It is what the data, the journal, the API and
  the rules name; labels change freely. The data points to these rows with
  a relation, so the database refuses an unknown key and the deletion of a
  row in use (`ConfigurationReferencesTest`); entities take the row and
  give back its key only.
- **The application reads an immutable definition, never the rows.**
  `Config/DefinitionLoader` is the one place that knows how the tables fit;
  everything else asks `ConfigRegistry` for the `InstanceDefinition`, read
  once per request or message, without a shared cache.
  `ConfigRegistry::row()` is the one way to a row. The definition judges
  nothing, so an unsound row is read and the administration still opens;
  an unconfigured instance has an empty definition and no page fails.
- **A change is a command, in force as soon as it ends**: no draft, no
  publication, so every command must leave a configuration the application
  can run. A rule of the configuration is written twice, in the handler
  that refuses a change (`ConfigChangeException`) and in `ConfigValidator`,
  which judges a whole definition: change both together.
  `ConfigDeletions` is the one place that says whether something may be
  deleted. A handler checks before it writes and ends with
  `ConfigWriting::settle()`. The commands implement `ConfigurationCommand`
  and run one at a time (`ConfigurationLock`).
- **An issue is open or closed by its step**: no issue copies the status of
  its place. SQL joins the place and reads `step.status`
  (`IssueOrder::step()`); PHP and Twig read the definition
  (`WorkflowProvider::placeOf()`, `issue_status(issue)`), never the
  relation. `Issue::$closedAt` is a fact of its own, set by a move only.
  `RemoveWorkflowPlace` is the one configuration change that writes issues.
- **A choice of a field has a value kept for good**; only its label
  changes.
- **A new instance installs its starter configuration, once**
  (`Config/StarterKit`, `app:config:install`): nothing is ever compared nor
  applied again. A later version changes the configuration with Doctrine
  migrations written in SQL against the `config_…` tables. A new
  `Permission` case is granted to nobody until a migration or an
  administrator grants it.
- **Addresses**: a list in the plural (`/places`, `/places/new`), one
  element in the singular followed by its key (`/place/to_test`), so any
  key is allowed, `new` included.

## Conventions

- Code, identifiers, comments, tests, fixtures, commit messages and this
  file are in English. French lives only in the translation catalogues.
- **"Agency" is not a term of the application**: say *internal* and
  *external* users. *Client* stays where it names a role of the
  configuration, a workspace, or fixture data.
- **One language per instance** (`CAIRN_LOCALE`), no per-user locale.
  Interface strings go through translation keys named by domain
  (`status.open`, `issue.action.create`), never English sentences; no
  hardcoded labels in Twig or PHP; English and French are shipped, and
  every `Permission` case comes with `permission.<value>.label` and `.help`
  (`PermissionTest`). Content written by administrators or users
  (configuration labels, issue and comment text) is data: displayed as-is,
  never passed to the translator.
- Follow https://symfony.com/doc/current/best_practices.html: PHP
  attributes for all framework metadata (no YAML or XML routing),
  autowiring with `#[Autowire]` and `#[Target]` where a type-hint can't
  express it, thin controllers extending `AbstractController`, `readonly`
  for DTOs, commands, events and definition objects (not for a service
  that may become lazy), and the framework before any infrastructure of
  our own.
- Never call `new \DateTime*()`, `date()` or `time()`: entities use
  `Symfony\Component\Clock\now()`, services inject `ClockInterface`, tests
  freeze time with `ClockSensitiveTrait::mockTime()`.
- **A schema change is a migration**, made with `castor db:migration`
  (`doctrine:migrations:diff`) once the entities say it, and never edited
  once merged: an instance ran it. The tables the framework keeps in the
  database (sessions, `cache.app`, Messenger) are in the migrations too,
  which are therefore generated in `dev`, never in `test`. The tests
  derive their schema from the entities (`tests/bootstrap.php`); `castor
  qa:migrations` and the CI check that the migrations give the same.
- `.env` holds defaults only. Real secrets go in `.env.local` or the
  secrets vault.

## Development environment

Development runs in Docker (`compose.yaml`), driven by Castor (`castor.php`
and `.castor/`). Commands run inside the `cli` container, never on the
host.

- `castor install` builds everything and loads the development data;
  `castor start` and `castor stop` afterwards; `castor list` shows every
  task. `castor start` applies the migrations a pull brought (`castor
  db:migrate`); no container migrates by itself.
- Services: `php` (FrankenPHP with its Mercure hub,
  <http://localhost:8000>), `cli`, `messenger` (`messenger:consume async
  scheduler_default`), `vite`, `storia`, `database` (PostgreSQL 18) and
  `mailer` (Mailpit, <http://localhost:8025>) and `authelia` (single
  sign-on, below), and `widget`, which builds the script of the widget
  again when `assets/widget/` changes. The Caddy of `php` also serves a
  site to try the widget on, <http://staging.localhost:8001> (below).
- `castor console <command>`, `castor composer …`, `castor npm …`,
  `castor sh`. The `messenger` worker loads the code once: `castor
  workers:restart` after changing what it runs.
- `php` runs FrankenPHP in worker mode: the kernel and its services
  outlive the request, as they outlive the message in `messenger`. A
  service that remembers something implements `ResetInterface`, or
  forgets it where its work starts. The workers start again by themselves
  when the code changes (`FRANKENPHP_WORKER_CONFIG` in `compose.yaml`); a
  path they should follow is added there.
- `castor db:fixtures` resets the dev database and loads
  `src/Story/AppStory` then `VolumeStory`, through the real commands under
  a mocked clock, nothing drawn at random. Every password is `cairn`;
  `admin@cairn.test` is an administrator. Léa Fontaine signs in through
  Authelia instead.
- Single sign-on: the `authelia` service is the identity provider of the
  stack (`OIDC_*` in `.env.dev`, `docker/authelia/`), at
  <https://authelia.localhost:9443>. Both it and `oidc_login` require
  HTTPS, so the Caddy of `php` serves it with a certificate of its own
  authority (`CADDY_EXTRA_CONFIG` in `compose.yaml`: the browser warns
  once), which Caddy installs in the container so that PHP trusts it:
  nothing in `config/` knows Authelia. A `*.localhost` name is the container for PHP and the host
  for the browser, hence the same port on both sides. Two people, password
  `cairn`: `lea` is Léa Fontaine of the development data, the one account
  that signs in that way and so has no password; `hugo` has no account
  and is refused. Another provider goes in `.env.local`, with the
  redirect URI `http://localhost:8000/login/sso/callback`.
- The widget: `docker/demo-site/` is a site being reviewed, static pages
  the Caddy of `php` serves on a port of their own (`CADDY_EXTRA_CONFIG`
  in `compose.yaml`), declared on MD-SPT by the development data. It is
  another site than Cairn for the browser, which is the point: a second
  port of `localhost` would not be. Its port is fixed: the development
  data declare the address. One request fails on purpose, one
  image is missing and one page has a strict Content-Security-Policy; `live.html` loads the widget
  as production does, on demand. Reached by the address of
  the machine on the network, the same pages are a site without HTTPS:
  declare that address on the project to see the widget without its
  screenshot, or on a phone. Nothing of it is in the production image.
- By hand: `castor console app:notifications:send --now` sends the mails
  that wait, `app:automations:run` the time rules, `app:attachments:prune
  --dry-run` the cleaning of files.
- When something fails, read `var/log/dev.log` and the web profiler before
  changing code. Discover, don't guess: `debug:router`, `debug:container`,
  `debug:autowiring <name>`, `debug:config <bundle>`, the source under
  `vendor/`.
- Prefer `castor console make:*` with every argument and
  `--no-interaction`; a maker that prompts hangs a non-interactive shell.

## Production image

- **One `Dockerfile`, two targets**: `dev` is what `compose.yaml` runs,
  `prod` what is published (`.github/workflows/docker.yaml`), with
  `compose.prod.yaml` as its example. The `prod` image is the web server
  and the worker alike: the command chooses. It serves in worker mode, as
  `dev` does.
- **A container keeps nothing.** Sessions, locks and the `cache.app` pool
  (the state of the schedule, the rate limiters, the restart signal of the
  workers, the MCP sessions) are in the database, in every environment but
  `test`; logs go to stderr; files live under `/data` (`ATTACHMENTS_DIR`,
  `IMPORTS_DIR`), the one volume. Nothing that must last, or that two
  processes share, is written under `var/`.
- **The entrypoint writes nothing unless asked to.** It refuses to start
  without its secrets, and with `CAIRN_AUTO_MIGRATE=1` the web server
  applies the migrations before it starts: the web server alone, so two
  containers never migrate at once, and the worker of `compose.prod.yaml`
  waits for it. Nothing else is installed at startup.
- The image is configured by its environment alone, runs unprivileged and
  on a read-only root filesystem (`/data` and `/tmp` apart).
  `docker/Caddyfile.prod` has one site address: an address per scheme
  would be a Mercure hub per scheme. The hub checks who a token was signed
  for, so `MERCURE_PUBLIC_URL` is a full address, which the entrypoint
  names the hub by.
- `docker/smoke-test.sh` starts the image the way `compose.prod.yaml`
  tells an operator to; the CI runs it before publishing. The three change
  together.

## Testing

Functional tests extend `WebTestCase`; handler and service tests extend
`KernelTestCase` against a real PostgreSQL database, every test rolled back
by `dama/doctrine-test-bundle`. Sequences are not rolled back, so a test
never assumes an id. The CI runs the suite on PostgreSQL 17 and on 18.

- Tests own their data: handler tests build it with `AccessFixtures` and
  `IssueFixtures` under the small configuration of
  `tests/Config/Fixture/DefinitionFactory`
  (`KernelHelpers::applyConfiguration()`); page and component tests load
  `tests/Scene/ShopScene`. API tests extend `tests/Api/ApiTestCase`, MCP
  tests `tests/Api/Mcp/McpTestCase`. The test environment has no identity
  provider: `tests/Security/SingleSignOnEnvironment` gives a test one
  (before the kernel boots), `SingleSignOnProvider` also answers as the
  provider. The development story is loaded only
  by the tests that compare a PHP rule with its SQL, and by `AppStoryTest`.
- `castor test` runs the suite in parallel (ParaTest), each process with
  its own database, folders, cache pool and locks: a test that touches
  anything else shared between processes, a file under `var/` above all,
  will fail one run in ten. With arguments PHPUnit runs alone (`castor test
  --filter IssueListTest`).
- The Storia snapshots run with the suite; after a deliberate change of a
  component, review the diff before `castor qa:storia --update`.
- A feature isn't done until it has a test that exercises it the way a
  caller would: an HTTP request for a controller, a command or query
  dispatched on its bus for a handler. Not just "it didn't throw".

## Quality tools

`castor qa` runs every check the CI runs (`.github/workflows/ci.yaml`) and
must pass before handing work over: `castor cs` (php-cs-fixer, `@Symfony`
and `@Symfony:risky` plus `declare(strict_types=1)`), `castor phpstan`
(level 8, Symfony and Doctrine extensions), `castor lint`
(`lint:container`, `lint:twig`, `lint:yaml`), `castor lsp` (Symfony
Language Tools: routes, services, templates, translation keys), `castor
qa:migrations` (the dev database ran them all, and they give the schema of
the entities) and `castor test` (PHPUnit, Storia snapshots included). The
CI also builds the assets (`npm ci && npm run build`).
