<?php

declare(strict_types=1);

use App\Models\User;
use App\Repositories\Attributes\WithoutClinic;
use App\Repositories\Contracts\UserRepositoryInterface;
use Symfony\Component\Finder\Finder;

const USER_ISOLATION_MODEL = 'App\\Models\\User';

const USER_ISOLATION_MODELS_NAMESPACE = 'App\\Models';

const USER_ISOLATION_RAW_QUERY_METHODS = [
    'table', 'from', 'join', 'leftJoin', 'rightJoin', 'crossJoin', 'joinWhere', 'leftJoinWhere', 'rightJoinWhere',
];

const USER_ISOLATION_INSTANCE_QUERY_METHODS = ['getTable', 'newQuery', 'newModelQuery'];

const USER_ISOLATION_WRITE_ONLY_METHODS = ['create'];

const USER_ISOLATION_REPOSITORY_CHANNEL = 'app/Repositories/Eloquent/UserRepository.php';

const USER_ISOLATION_ALLOWED_QUERIES = [
    'app/Repositories/Concerns/QueriesProfessionalsInClinic.php::withProfessionalProfileInClinic' => 'filtra pelo perfil profissional na clínica recebida',
    'app/Repositories/Concerns/QueriesUsersByRoleInClinic.php::withRoleInClinic' => 'filtra users.clinic_id e o team do papel pela clínica recebida',
    'app/Repositories/Eloquent/AppointmentActivityRepository.php::recentForClinic' => 'join pelos atendimentos da clínica recebida',
    'app/Repositories/Eloquent/AppointmentRepository.php::sumCompletedPriceByProfessionalBetween' => 'join pelos atendimentos da clínica recebida',
    'app/Repositories/Eloquent/ClientRepository.php::clientsQuery' => 'filtra users.clinic_id pela clínica recebida',
    'app/Repositories/Eloquent/ClientRepository.php::create' => 'grava cliente novo, sem ler os existentes',
    'app/Repositories/Eloquent/ClientRepository.php::cpfExistsInClinic' => 'filtra clinic_id pela clínica recebida',
    'app/Repositories/Eloquent/ClinicPurgeRepository.php::purge' => 'elimina só os usuários da clínica recebida',
    'app/Repositories/Eloquent/FeatureSourceRepository.php::clientsOf' => 'filtra users.clinic_id pela clínica recebida',
];

const USER_ISOLATION_ALLOWED_CALLERS = [
    'app/Models/User.php::findForPassport->findByEmail' => 'Passport: login parte do e-mail',
    'app/OAuth/Grants/ClinicOnboardingGrant.php::ownerOf->find' => 'convite: o grant parte do titular do token',
    'app/Rules/UniqueEmail.php::validate->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Appointment/AppointmentResourceReservation.php::lockProfessionalAndRooms->lockForUpdate' => 'trava profissional já conferido na clínica',
    'app/Services/Appointment/AppointmentReviewFlagging.php::flagOutsideSchedule->lockForNoKeyUpdate' => 'trava profissionais dos atendimentos da clínica',
    'app/Services/Appointment/AppointmentReviewFlagging.php::flagForDeactivatedProfessional->lockForNoKeyUpdate' => 'trava o profissional recebido como instância',
    'app/Services/Auth/AuthService.php::rotate->find' => 'renovação: titular do refresh token',
    'app/Services/Auth/EmailChangeService.php::request->lockForUpdate' => 'troca de e-mail: o próprio usuário',
    'app/Services/Auth/EmailChangeService.php::resend->lockForUpdate' => 'troca de e-mail: o próprio usuário',
    'app/Services/Auth/EmailChangeService.php::resend->find' => 'troca de e-mail: o próprio usuário',
    'app/Services/Auth/EmailChangeService.php::claimPendingChange->lockForUpdate' => 'troca de e-mail: titular do token',
    'app/Services/Auth/EmailChangeService.php::claimPendingChange->find' => 'troca de e-mail: titular do token',
    'app/Services/Auth/EmailChangeService.php::swapToPendingEmail->find' => 'troca de e-mail: titular do token',
    'app/Services/Auth/LoginLockService.php::ensureNotLocked->findByEmail' => 'login parte do e-mail',
    'app/Services/Auth/LoginLockService.php::registerFailures->findByEmail' => 'login parte do e-mail',
    'app/Services/Auth/LoginLockService.php::registerFailures->find' => 'login: releitura da conta já localizada',
    'app/Services/Auth/LoginLockService.php::lockOnce->find' => 'login: releitura da conta já localizada',
    'app/Services/Auth/PasswordResetService.php::requestReset->findByEmail' => 'reset de senha parte do e-mail',
    'app/Services/Auth/PasswordResetService.php::resetPassword->lockForUpdate' => 'reset de senha: titular do token',
    'app/Services/Auth/PasswordResetService.php::resetPassword->find' => 'reset de senha: titular do token',
    'app/Services/Auth/PortalRegistrationService.php::process->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Auth/PortalRegistrationService.php::confirm->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Auth/SetupTourService.php::complete->markSetupTourCompleted' => 'o próprio usuário',
    'app/Services/Clinic/ClinicOnboardingService.php::resendInvitation->findByEmail' => 'convite parte do e-mail',
    'app/Services/Clinic/ClinicOnboardingService.php::exchangeInvitation->find' => 'convite: titular do token',
    'app/Services/Clinic/ClinicProvisioningService.php::provision->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Clinic/ClinicRegistrationService.php::process->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Clinic/ClinicRegistrationService.php::confirm->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/Professional/ProfessionalAbsenceService.php::schedule->lockForUpdate' => 'trava o profissional já resolvido pelo binding',
    'app/Services/Professional/ProfessionalAbsenceService.php::reschedule->lockForUpdate' => 'trava o profissional já resolvido pelo binding',
    'app/Services/User/UserService.php::create->emailExistsIncludingTrashed' => 'e-mail único no sistema todo',
    'app/Services/User/UserService.php::update->lockForNoKeyUpdate' => 'trava o usuário já resolvido pelo binding',
];

interface UserIsolationFixtureRepository
{
    public function scopedSearch(string $clinicId, string $term): array;

    public function refresh(User $user): User;

    #[WithoutClinic('Conta localizada pelo token do link.')]
    public function findByToken(string $token): ?User;

    public function findByName(string $name): ?User;

    public function findColleague(User $actor, string $id): ?User;

    public function countByClinicNamedOtherwise(string $tenant): int;

    public function touchLogin(User $user, DateTimeInterface $at): void;
}

/**
 * @return list<array{0: int, 1: string, 2: int}|string>
 */
function userIsolationTokens(string $source): array
{
    return array_values(array_filter(
        token_get_all($source),
        fn ($token): bool => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
    ));
}

function userIsolationIsToken(mixed $token, int $type, ?string $text = null): bool
{
    return is_array($token) && $token[0] === $type && ($text === null || strcasecmp($token[1], $text) === 0);
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 * @return list<string>
 */
function userIsolationModelAliases(array $tokens): array
{
    $aliases = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (userIsolationIsToken($tokens[$i], T_NAMESPACE) && is_array($tokens[$i + 1] ?? null)
            && $tokens[$i + 1][1] === USER_ISOLATION_MODELS_NAMESPACE) {
            $aliases[] = 'User';
        }

        if (! userIsolationIsToken($tokens[$i], T_USE) || ($tokens[$i + 1] ?? null) === '(') {
            continue;
        }

        $statement = '';

        for ($j = $i + 1; $j < $count && $tokens[$j] !== ';'; $j++) {
            $statement .= match (true) {
                userIsolationIsToken($tokens[$j], T_AS) => ' as ',
                is_array($tokens[$j]) => $tokens[$j][1],
                default => $tokens[$j],
            };
        }

        [$prefix, $items] = preg_match('/^(.*)\{(.*)\}$/s', $statement, $group) === 1
            ? [$group[1], $group[2]]
            : ['', $statement];

        foreach (explode(',', $items) as $item) {
            [$name, $alias] = array_pad(explode(' as ', trim($item)), 2, null);

            if (ltrim($prefix.trim($name), '\\') === USER_ISOLATION_MODEL) {
                $aliases[] = $alias === null ? 'User' : trim($alias);
            }
        }
    }

    return $aliases;
}

/**
 * @param  list<string>  $aliases
 */
function userIsolationIsModelName(mixed $token, array $aliases): bool
{
    return is_array($token) && (
        ($token[0] === T_STRING && in_array($token[1], $aliases, true))
        || (in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && ltrim($token[1], '\\') === USER_ISOLATION_MODEL)
    );
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 * @param  list<string>  $aliases
 * @return array{0: int, 1: int}|null
 */
function userIsolationInstanceQuery(array $tokens, int $i, array $aliases): ?array
{
    if (! userIsolationIsToken($tokens[$i], T_NEW) || ! userIsolationIsModelName($tokens[$i + 1] ?? null, $aliases)) {
        return null;
    }

    $next = $i + 2;

    if (($tokens[$next] ?? null) === '(' && ($tokens[$next + 1] ?? null) === ')') {
        $next += 2;
    }

    if (($tokens[$next] ?? null) === ')') {
        $next++;
    }

    $method = $tokens[$next + 1] ?? null;

    return userIsolationIsToken($tokens[$next] ?? null, T_OBJECT_OPERATOR)
        && userIsolationIsToken($method, T_STRING)
        && in_array($method[1], USER_ISOLATION_INSTANCE_QUERY_METHODS, true)
        && ($tokens[$next + 2] ?? null) === '('
            ? [$next + 1, $method[2]]
            : null;
}

/**
 * @return list<array{function: string, line: int}>
 */
function userIsolationUnscopedQueries(string $source): array
{
    $tokens = userIsolationTokens($source);
    $aliases = userIsolationModelAliases($tokens);
    $queries = [];
    $function = '';
    $count = count($tokens);

    for ($i = 0; $i + 3 < $count; $i++) {
        if (userIsolationIsToken($tokens[$i], T_FUNCTION)) {
            $name = ($tokens[$i + 1] ?? null) === '&' ? ($tokens[$i + 2] ?? null) : ($tokens[$i + 1] ?? null);
            $function = userIsolationIsToken($name, T_STRING) ? $name[1] : $function;
        }

        if (($instanceQuery = userIsolationInstanceQuery($tokens, $i, $aliases)) !== null) {
            $queries[] = ['function' => $function, 'line' => $instanceQuery[1]];
            $i = $instanceQuery[0];

            continue;
        }

        [$receiver, $operator, $method, $open] = [$tokens[$i], $tokens[$i + 1], $tokens[$i + 2], $tokens[$i + 3]];

        if ($open !== '(' || ! userIsolationIsToken($method, T_STRING) || ! is_array($operator)) {
            continue;
        }

        $isModelStaticCall = $operator[0] === T_DOUBLE_COLON && userIsolationIsModelName($receiver, $aliases);

        $argument = $tokens[$i + 4] ?? null;
        $isRawUsersQuery = in_array($operator[0], [T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && in_array($method[1], USER_ISOLATION_RAW_QUERY_METHODS, true)
            && userIsolationIsToken($argument, T_CONSTANT_ENCAPSED_STRING)
            && preg_match('/^users(\s+as\s+\w+)?$/i', trim(substr($argument[1], 1, -1))) === 1;

        if ($isModelStaticCall || $isRawUsersQuery) {
            $queries[] = ['function' => $function, 'line' => $method[2]];
        }
    }

    return $queries;
}

/**
 * @return list<int>
 */
function userIsolationUnscopedQueryLines(string $source): array
{
    return array_column(userIsolationUnscopedQueries($source), 'line');
}

/**
 * @param  array<string, string>  $sources
 * @return array<string, list<int>>
 */
function userIsolationQueriesByMethod(array $sources): array
{
    $found = [];

    foreach ($sources as $path => $source) {
        if ($path === USER_ISOLATION_REPOSITORY_CHANNEL) {
            continue;
        }

        foreach (userIsolationUnscopedQueries($source) as $query) {
            $found["{$path}::{$query['function']}"][] = $query['line'];
        }
    }

    return $found;
}

/**
 * @param  class-string  $interface
 * @return list<string>
 */
function userIsolationMethodsWithoutClinic(string $interface): array
{
    $offenders = [];

    foreach ((new ReflectionClass($interface))->getMethods() as $method) {
        if ($method->getAttributes(WithoutClinic::class) !== []) {
            continue;
        }

        $types = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $types[$parameter->getName()] = $type instanceof ReflectionNamedType ? $type->getName() : null;
        }

        $receivesClinic = ($types['clinicId'] ?? null) === 'string';
        $receivesUser = in_array(User::class, $types, true);
        $searchesBeyondUser = array_filter(
            $types,
            fn (?string $type): bool => $type === null || in_array($type, ['string', 'int'], true),
        ) !== [];

        if (! $receivesClinic && (! $receivesUser || $searchesBeyondUser)) {
            $offenders[] = $method->getName();
        }
    }

    return $offenders;
}

/**
 * @return list<string>
 */
function userIsolationUnscopedRepositoryMethods(): array
{
    $methods = [];

    foreach ((new ReflectionClass(UserRepositoryInterface::class))->getMethods() as $method) {
        if ($method->getAttributes(WithoutClinic::class) !== []
            && ! in_array($method->getName(), USER_ISOLATION_WRITE_ONLY_METHODS, true)) {
            $methods[] = $method->getName();
        }
    }

    return $methods;
}

function userIsolationIsRepositoryName(mixed $token): bool
{
    return is_array($token)
        && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
        && preg_match('/(^|\\\\)UserRepository(Interface)?$/', $token[1]) === 1;
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 */
function userIsolationRepositoryClassArgumentEnd(array $tokens, int $open): ?int
{
    $isClassArgument = ($tokens[$open] ?? null) === '('
        && userIsolationIsRepositoryName($tokens[$open + 1] ?? null)
        && userIsolationIsToken($tokens[$open + 2] ?? null, T_DOUBLE_COLON)
        && userIsolationIsToken($tokens[$open + 3] ?? null, T_CLASS)
        && ($tokens[$open + 4] ?? null) === ')';

    return $isClassArgument ? $open + 4 : null;
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 */
function userIsolationIsMakeCall(array $tokens, int $operator): bool
{
    return userIsolationIsToken($tokens[$operator] ?? null, T_OBJECT_OPERATOR)
        && userIsolationIsToken($tokens[$operator + 1] ?? null, T_STRING, 'make');
}

/**
 * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
 */
function userIsolationContainerLookupEnd(array $tokens, int $i): ?int
{
    $token = $tokens[$i] ?? null;
    $helper = is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
        ? strtolower(ltrim($token[1], '\\'))
        : null;

    if (in_array($helper, ['app', 'resolve'], true)
        && ($end = userIsolationRepositoryClassArgumentEnd($tokens, $i + 1)) !== null) {
        return $end;
    }

    if ($helper === 'app' && ($tokens[$i + 1] ?? null) === '(' && ($tokens[$i + 2] ?? null) === ')'
        && userIsolationIsMakeCall($tokens, $i + 3)) {
        return userIsolationRepositoryClassArgumentEnd($tokens, $i + 5);
    }

    if (userIsolationIsToken($token, T_VARIABLE, '$this')
        && userIsolationIsToken($tokens[$i + 1] ?? null, T_OBJECT_OPERATOR)
        && userIsolationIsToken($tokens[$i + 2] ?? null, T_STRING, 'app')
        && userIsolationIsMakeCall($tokens, $i + 3)) {
        return userIsolationRepositoryClassArgumentEnd($tokens, $i + 5);
    }

    return null;
}

/**
 * @param  list<string>  $unscopedMethods
 * @return list<string>
 */
function userIsolationUnscopedCalls(string $source, array $unscopedMethods): array
{
    $tokens = userIsolationTokens($source);
    $count = count($tokens);
    $handles = [];

    for ($i = 0; $i + 1 < $count; $i++) {
        if (userIsolationIsRepositoryName($tokens[$i]) && userIsolationIsToken($tokens[$i + 1], T_VARIABLE)) {
            $handles[] = substr($tokens[$i + 1][1], 1);
        }

        if (userIsolationIsToken($tokens[$i], T_VARIABLE) && $tokens[$i + 1] === '='
            && userIsolationContainerLookupEnd($tokens, $i + 2) !== null) {
            $handles[] = substr($tokens[$i][1], 1);
        }
    }

    $calls = [];
    $function = '';

    for ($i = 0; $i < $count; $i++) {
        if (userIsolationIsToken($tokens[$i], T_FUNCTION)) {
            $name = ($tokens[$i + 1] ?? null) === '&' ? ($tokens[$i + 2] ?? null) : ($tokens[$i + 1] ?? null);
            $function = userIsolationIsToken($name, T_STRING) ? $name[1] : $function;
        }

        $receiverEnd = userIsolationContainerLookupEnd($tokens, $i) ?? match (true) {
            userIsolationIsToken($tokens[$i], T_VARIABLE, '$this')
                && userIsolationIsToken($tokens[$i + 1] ?? null, T_OBJECT_OPERATOR)
                && userIsolationIsToken($tokens[$i + 2] ?? null, T_STRING)
                && in_array($tokens[$i + 2][1], $handles, true) => $i + 2,
            userIsolationIsToken($tokens[$i], T_VARIABLE)
                && in_array(substr($tokens[$i][1], 1), $handles, true) => $i,
            default => null,
        };

        if ($receiverEnd === null) {
            continue;
        }

        $operator = $tokens[$receiverEnd + 1] ?? null;
        $method = $tokens[$receiverEnd + 2] ?? null;

        if (is_array($operator) && in_array($operator[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && userIsolationIsToken($method, T_STRING)
            && ($tokens[$receiverEnd + 3] ?? null) === '('
            && in_array($method[1], $unscopedMethods, true)) {
            $calls[] = "{$function}->{$method[1]}";
        }
    }

    return $calls;
}

/**
 * @return array<string, string>
 */
function userIsolationApplicationSources(): array
{
    $sources = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php')->sortByName() as $file) {
        $sources["app/{$file->getRelativePathname()}"] = $file->getContents();
    }

    return $sources;
}

it('só admite User:: estático ou query crua na tabela users no UserRepository e nos métodos de repositório autorizados', function (): void {
    $found = userIsolationQueriesByMethod(userIsolationApplicationSources());

    $unauthorized = array_map(
        fn (string $method): string => "{$method} (linha ".implode(', ', $found[$method]).')',
        array_values(array_diff(array_keys($found), array_keys(USER_ISOLATION_ALLOWED_QUERIES))),
    );
    $stale = array_values(array_diff(array_keys(USER_ISOLATION_ALLOWED_QUERIES), array_keys($found)));

    expect($unauthorized)->toBe([], "Consulta de usuário fora do UserRepository e da lista:\n".implode("\n", $unauthorized))
        ->and($stale)->toBe([], "Entrada da lista sem consulta correspondente:\n".implode("\n", $stale));
});

it('exige clínica, instância de User sem outro critério de busca ou #[WithoutClinic] em todo método do UserRepositoryInterface', function (): void {
    expect(userIsolationMethodsWithoutClinic(UserRepositoryInterface::class))->toBe([]);
});

it('só admite chamada a método sem clínica do UserRepository nos chamadores autorizados', function (): void {
    $unscopedMethods = userIsolationUnscopedRepositoryMethods();
    $found = [];

    foreach (userIsolationApplicationSources() as $path => $source) {
        foreach (userIsolationUnscopedCalls($source, $unscopedMethods) as $call) {
            $found["{$path}::{$call}"] = true;
        }
    }

    $unauthorized = array_values(array_diff(array_keys($found), array_keys(USER_ISOLATION_ALLOWED_CALLERS)));
    $stale = array_values(array_diff(array_keys(USER_ISOLATION_ALLOWED_CALLERS), array_keys($found)));

    expect($unscopedMethods)->toContain('find', 'findByEmail')
        ->and($unauthorized)->toBe([], "Chamador sem clínica fora da lista:\n".implode("\n", $unauthorized))
        ->and($stale)->toBe([], "Entrada da lista sem chamada correspondente:\n".implode("\n", $stale));
});

it('reconhece como violação a consulta de usuário sem clínica', function (string $source, array $lines): void {
    expect(userIsolationUnscopedQueryLines($source))->toBe($lines);
})->with([
    'User::where importado' => ["<?php\nuse App\\Models\\User;\n\$x = User::where('email', \$e)->first();", [3]],
    'User com alias' => ["<?php\nuse App\\Models\\User as Account;\nAccount::query()->get();", [3]],
    'User em import agrupado' => ["<?php\nuse App\\Models\\{Room, User};\nUser::query()->get();", [3]],
    'User com alias em import agrupado' => ["<?php\nuse App\\Models\\{Room, User as Account};\nAccount::query()->get();", [3]],
    'User totalmente qualificado' => ["<?php\n\\App\\Models\\User::find(\$id);", [2]],
    'User no namespace dos models sem import' => ["<?php\nnamespace App\\Models;\nUser::query()->get();", [3]],
    'DB::table users' => ["<?php\nDB::table('users')->where('id', \$id)->first();", [2]],
    'join em users' => ["<?php\n\$q->join('users', 'users.id', '=', 'a.user_id');", [2]],
    'leftJoin em users com alias' => ["<?php\n\$q->leftJoin('users as u', 'u.id', '=', 'a.user_id');", [2]],
    'join em users encadeado' => ["<?php\nAppointment::query()->where('a', 1)\n->join('users', 'users.id', '=', 'a.user_id');", [3]],
    'DB::table com a tabela tirada do User' => ["<?php\nuse App\\Models\\User;\nDB::table((new User)->getTable())->where('id', \$id)->first();", [3]],
    'newQuery numa instância de User' => ["<?php\nuse App\\Models\\User;\n(new User())->newQuery()->find(\$id);", [3]],
    'newModelQuery numa instância de User totalmente qualificado' => ["<?php\nnew \\App\\Models\\User()->newModelQuery()->get();", [2]],
]);

it('não acusa referência ::class, outros models nem outras tabelas', function (string $source): void {
    expect(userIsolationUnscopedQueryLines($source))->toBe([]);
})->with([
    'User::class' => ["<?php\nuse App\\Models\\User;\n\$this->belongsTo(User::class);"],
    'outro model' => ["<?php\nuse App\\Models\\Room;\nRoom::query()->get();"],
    'outro model em import agrupado' => ["<?php\nuse App\\Models\\{Room, User as Account};\nRoom::query()->get();"],
    'User fora do namespace dos models' => ["<?php\nnamespace App\\Services;\nuse App\\DTOs\\User;\nUser::make();"],
    'tabela de nome parecido' => ["<?php\nDB::table('users_audit')->get();"],
    'tabela tirada de outro model' => ["<?php\nuse App\\Models\\{ClinicalRecord, User};\nDB::table((new ClinicalRecord)->getTable())->delete();"],
    'getMorphClass numa instância de User' => ["<?php\nuse App\\Models\\User;\n\$q->where('model_type', (new User)->getMorphClass());"],
]);

it('acusa User::query()->find num repositório fora da lista, e não no UserRepository', function (): void {
    $repository = "<?php\nnamespace App\\Repositories\\Eloquent;\nuse App\\Models\\User;\nclass FixtureRepository {\npublic function findAny(string \$id) { return User::query()->find(\$id); } }";

    $found = userIsolationQueriesByMethod([
        'app/Repositories/Eloquent/FixtureRepository.php' => $repository,
        USER_ISOLATION_REPOSITORY_CHANNEL => $repository,
    ]);

    expect($found)->toBe(['app/Repositories/Eloquent/FixtureRepository.php::findAny' => [5]])
        ->and(array_keys(USER_ISOLATION_ALLOWED_QUERIES))->not->toContain('app/Repositories/Eloquent/FixtureRepository.php::findAny');
});

it('reconhece método de repositório de usuário sem clínica, sem #[WithoutClinic] e sem User ou com User e outro critério de busca', function (): void {
    expect(userIsolationMethodsWithoutClinic(UserIsolationFixtureRepository::class))
        ->toBe(['findByName', 'findColleague', 'countByClinicNamedOtherwise']);
});

it('reconhece o chamador novo de método sem clínica, e só ele', function (string $source, array $calls): void {
    expect(userIsolationUnscopedCalls($source, ['find', 'findByEmail']))->toBe($calls);
})->with([
    'propriedade promovida' => [
        "<?php\nclass A { public function __construct(private readonly UserRepositoryInterface \$users) {}\npublic function show(string \$id) { return \$this->users->find(\$id); } }",
        ['show->find'],
    ],
    'nullsafe em propriedade com outro nome' => [
        "<?php\nclass A { public function __construct(private UserRepositoryInterface \$accounts) {}\npublic function show(string \$id) { return \$this->accounts?->find(\$id); } }",
        ['show->find'],
    ],
    'classe concreta injetada' => [
        "<?php\nclass A { public function __construct(private \\App\\Repositories\\Eloquent\\UserRepository \$users) {}\npublic function show(string \$id) { return \$this->users->find(\$id); } }",
        ['show->find'],
    ],
    'container direto' => [
        "<?php\nfunction lookup(string \$e) { return app(UserRepositoryInterface::class)->findByEmail(\$e); }",
        ['lookup->findByEmail'],
    ],
    'app()->make' => [
        "<?php\nfunction lookup(string \$e) { return app()->make(UserRepositoryInterface::class)->findByEmail(\$e); }",
        ['lookup->findByEmail'],
    ],
    'this->app->make com a classe concreta' => [
        "<?php\nclass A { public function lookup(string \$id) { return \$this->app->make(UserRepository::class)->find(\$id); } }",
        ['lookup->find'],
    ],
    'variável vinda do container' => [
        "<?php\nfunction lookup(string \$id) { \$repo = resolve(\\App\\Repositories\\Contracts\\UserRepositoryInterface::class);\nreturn \$repo->find(\$id); }",
        ['lookup->find'],
    ],
    'variável vinda do make com a classe concreta' => [
        "<?php\nfunction lookup(string \$id) { \$repo = app()->make(\\App\\Repositories\\Eloquent\\UserRepository::class);\nreturn \$repo->find(\$id); }",
        ['lookup->find'],
    ],
    'método com clínica' => [
        "<?php\nclass A { public function __construct(private UserRepositoryInterface \$users) {}\npublic function show(string \$c, string \$id) { return \$this->users->findForClinic(\$c, \$id); } }",
        [],
    ],
    'find de outro repositório' => [
        "<?php\nclass A { public function __construct(private UserRepositoryInterface \$users, private RoomRepositoryInterface \$rooms) {}\npublic function show(string \$id) { return \$this->rooms->find(\$id); } }",
        [],
    ],
    'repositório de nome terminado em UserRepository' => [
        "<?php\nclass A { public function __construct(private ClientUserRepository \$clients) {}\npublic function show(string \$id) { return app(ClientUserRepository::class)->find(\$id) ?? \$this->clients->find(\$id); } }",
        [],
    ],
]);
