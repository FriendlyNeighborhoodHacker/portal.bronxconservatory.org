<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../www/api/_lib/McpServer.php';

/**
 * The parts every API endpoint shares (docs/api-spec.md §1-§3): the
 * registry, authentication and scopes, parameter reading, the error codes,
 * the serializers, and the two money rules (review first; safe to retry).
 * The endpoints themselves are thin calls into the management classes, which
 * have their own tests.
 */
final class ApiFoundationTest extends TestCase
{
    private const TYPES = ['int', 'str', 'bool', 'date', 'time', 'ints', 'strs', 'json', 'semester', 'page'];

    private UserContext $admin;
    private string $log;

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = fx_admin_ctx();
        $this->log = sys_get_temp_dir() . '/bcm_api_test_' . bin2hex(random_bytes(4)) . '.log';
        ApiLog::setFileForTesting($this->log);
    }

    protected function tearDown(): void
    {
        ApiLog::setFileForTesting(null);
        @unlink($this->log);
        // Locations are reference rows test_reset_all() keeps; take back the ones made here.
        pdo()->exec("DELETE FROM locations WHERE name IN ('Annex', 'By hand', 'By API', 'By agent', 'By hand again')");
    }

    private function token(array|string $scopes = '*', ?UserContext $ctx = null): string
    {
        return ApiTokens::create($ctx ?? $this->admin, 'test', 'header', $scopes)['token'];
    }

    /** @return string[] 'area/file' for every endpoint file under www/api/ */
    private static function endpointFiles(): array
    {
        $root = realpath(__DIR__ . '/../../../www/api');
        $out = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->getExtension() === 'php' && !str_starts_with($relative, '_lib/')) {
                $out[] = substr($relative, 0, -4);
            }
        }
        sort($out);
        return $out;
    }

    // ── The registry ───────────────────────────────────────────────────────

    public function testEveryEndpointFileIsInTheRegistryAndEveryEntryHasAFile(): void
    {
        $registered = array_keys(Api::registry());
        sort($registered);
        $this->assertSame($registered, self::endpointFiles());
    }

    public function testEveryRegistryEntryIsWellFormed(): void
    {
        $names = [];
        foreach (Api::registry() as $key => $entry) {
            $this->assertMatchesRegularExpression('#^[a-z_]+/[a-z_]+$#', $key);
            $this->assertContains($entry['method'], ['GET', 'POST'], $key);
            $this->assertContains($entry['access'], ['signed_in', 'admin', 'developer'], $key);
            $this->assertNotSame('', trim($entry['summary']), $key);
            foreach (explode('+', $entry['scope']) as $scope) {
                $this->assertArrayHasKey($scope, ApiTokens::SCOPES, "{$key}: unknown scope {$scope}");
            }
            foreach ($entry['params'] as $name => $type) {
                $base = rtrim($type, '?');
                $this->assertTrue(in_array($base, self::TYPES, true) || str_starts_with($base, 'str:'), "{$key}: parameter {$name} has unknown type {$type}");
            }
            // Reads are GET and need only a read scope; writes are POST.
            if ($entry['method'] === 'GET') {
                $this->assertContains($entry['scope'], ['read', 'logs:read', 'sql:read'], "{$key}: a GET endpoint must not need a write scope");
            }
            // The file name is the MCP tool name, so it must be unique across areas.
            $name = substr($key, strrpos($key, '/') + 1);
            $this->assertArrayNotHasKey($name, $names, "{$key} and " . ($names[$name] ?? '') . ' share a file name');
            $names[$name] = $key;
        }
    }

    public function testNamingSaysWhatAnEndpointDoes(): void
    {
        foreach (Api::registry() as $key => $entry) {
            $name = substr($key, strrpos($key, '/') + 1);
            // Whatever sends email is a send_ endpoint behind email:send, and nothing else is.
            $this->assertSame(str_starts_with($name, 'send_'), $entry['scope'] === 'email:send', "{$key}: send_ and the email:send scope go together");
            // A preview writes nothing, so it is a GET.
            if (str_starts_with($name, 'preview_') || str_starts_with($name, 'get_') || str_starts_with($name, 'list_') || str_starts_with($name, 'search_')) {
                $this->assertSame('GET', $entry['method'], $key);
            }
            // Money that the site does not guard against a double submit is safe to retry here.
            if (in_array($name, ['record_payment', 'apply_scholarship', 'add_ledger_entry', 'move_student_credit_to_parent'], true)) {
                $this->assertSame('str', $entry['params']['request_id'] ?? null, "{$key} must take a request_id");
            }
            // Money that the site shows a line-item dialog for is reviewed here.
            if (in_array($name, ['set_reservation_status', 'delete_reservation', 'apply_installment_fees'], true)) {
                $this->assertSame('int', $entry['params']['expected_total_cents'] ?? null, "{$key} must take the reviewed total");
                $this->assertSame('billing:write', $entry['scope'], $key);
            }
        }
        // No endpoint makes a token or sets a password: an agent cannot widen its own reach.
        foreach (array_keys(Api::registry()) as $key) {
            $this->assertDoesNotMatchRegularExpression('/token|password(?!_reset)/', $key, $key);
        }
    }

    public function testEveryEndpointFileRunsThroughTheFrontDoor(): void
    {
        foreach (self::endpointFiles() as $key) {
            $source = (string)file_get_contents(__DIR__ . '/../../../www/api/' . $key . '.php');
            $this->assertStringContainsString("require_once __DIR__ . '/../_lib/api.php';", $source, $key);
            $this->assertSame(1, substr_count($source, 'Api::run(__FILE__,'), $key);
            // The API's caller comes from its token, never from a browser session.
            $this->assertStringNotContainsString('$_SESSION', $source, $key);
            $this->assertStringNotContainsString('current_user(', $source, $key);
        }
    }

    // ── Parameters ─────────────────────────────────────────────────────────

    public function testParametersAreReadAndCheckedAsDeclared(): void
    {
        $spec = ['id' => 'int', 'name' => 'str?', 'grade' => 'int?', 'on' => 'bool?', 'day' => 'date?', 'at' => 'time?', 'ids' => 'ints?',
                 'tags' => 'strs?', 'slots' => 'json?', 'role' => 'str:mother|father?', 'page' => 'page'];
        $p = Api::readParams($spec, ['id' => '12', 'name' => '  Ana ', 'on' => '1', 'day' => '2030-12-06', 'at' => '9:30', 'ids' => '[3, 4]',
                                     'tags' => '["Piano","Violin"]', 'slots' => '[{"a":1}]', 'role' => 'mother', 'limit' => '5000']);
        $this->assertSame(12, $p['id']);
        $this->assertSame('Ana', $p['name']);
        $this->assertTrue($p['on']);
        $this->assertSame('2030-12-06', $p['day']);
        $this->assertSame('09:30', $p['at']);
        $this->assertSame([3, 4], $p['ids']);
        $this->assertSame(['Piano', 'Violin'], $p['tags']);
        $this->assertSame([['a' => 1]], $p['slots']);
        $this->assertSame('mother', $p['role']);
        $this->assertSame(Api::MAX_LIMIT, $p['limit']);
        $this->assertSame(0, $p['offset']);
        $this->assertArrayNotHasKey('grade', $p, 'an optional parameter that was not sent is absent, so an update leaves the field alone');

        // sent empty means "clear it" / "not said"
        $cleared = Api::readParams($spec, ['id' => 1, 'name' => '', 'grade' => '', 'on' => '', 'day' => '']);
        $this->assertSame('', $cleared['name']);
        $this->assertNull($cleared['grade']);
        $this->assertNull($cleared['on'], 'an optional flag sent empty is unset, not false (attendance: unmarked, not missed)');
        $this->assertNull($cleared['day']);
        $this->assertSame([5, 6], Api::readParams(['ids' => 'ints'], ['ids' => '5,6'])['ids']);
        $this->assertSame([7], Api::readParams(['ids' => 'ints'], ['ids' => [7]])['ids'], 'a JSON body sends a real array');
        $this->assertFalse(Api::readParams(['on' => 'bool'], ['on' => false])['on']);

        foreach ([[[], 'Missing required parameter: id'], [['id' => 'abc'], 'whole number'], [['id' => 1, 'day' => '12/6/2030'], 'YYYY-MM-DD'],
                  [['id' => 1, 'at' => '25:00'], 'HH:MM'], [['id' => 1, 'role' => 'boss'], 'one of: mother, father'], [['id' => 1, 'on' => 'maybe'], '1 or 0'],
                  [['id' => 1, 'ids' => 'x'], 'whole number'], [['id' => 1, 'limit' => '-1'], 'negative']] as [$bag, $why]) {
            try {
                Api::readParams($spec, $bag);
                $this->fail('accepted ' . json_encode($bag));
            } catch (ApiException $e) {
                $this->assertSame('bad_request', $e->errorCode);
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testAnOmittedSemesterIsTheCurrentOneAndAnUnknownOneIsNotFound(): void
    {
        try {
            Api::readParams(['semester_id' => 'semester'], []);
            $this->fail('no semester exists yet');
        } catch (NotFoundException $e) {
            $this->assertStringContainsString('No semester', $e->getMessage());
        }
        $past = fx_semester($this->admin, 'fall', 2020, '2020-09-01', '2020-12-20');
        $current = SemesterManagement::createSemester($this->admin, 'spring', (int)date('Y'), date('Y-m-d', strtotime('-1 month')), date('Y-m-d', strtotime('+1 month')));
        $this->assertSame($current, Api::readParams(['semester_id' => 'semester'], [])['semester_id']);
        $this->assertSame($past, Api::readParams(['semester_id' => 'semester'], ['semester_id' => (string)$past])['semester_id']);
        $this->expectException(NotFoundException::class);
        Api::readParams(['semester_id' => 'semester'], ['semester_id' => '99999']);
    }

    // ── Errors ─────────────────────────────────────────────────────────────

    public function testExceptionsBecomeTheDocumentedErrorCodes(): void
    {
        $code = fn(\Throwable $e): array => array_slice(Api::errorFor($e), 0, 2);
        $this->assertSame(['forbidden', 'Admins only'], $code(new ForbiddenException('Admins only')));
        $this->assertSame(['not_found', 'Lesson not found.'], $code(new NotFoundException('Lesson not found.')));
        $this->assertSame(['conflict', 'Taken.'], $code(new ConflictException('Taken.')));
        $this->assertSame(['validation_failed', 'A student is required.'], $code(new InvalidArgumentException('A student is required.')));
        $this->assertSame(['scope_required', 'x'], $code(new ApiException('scope_required', 'x')));

        // A database or PHP error says so plainly and keeps its detail for the log.
        [$errorCode, $message, $logged] = Api::errorFor(new PDOException('SQLSTATE[42S22]: Unknown column secret_thing'));
        $this->assertSame('server_error', $errorCode);
        $this->assertStringNotContainsString('secret_thing', $message);
        $this->assertStringContainsString('secret_thing', $logged);
        $this->assertSame('server_error', Api::errorFor(new TypeError('boom'))[0]);

        // The management classes really do throw them, with the messages the pages have always shown,
        // and each is still caught by the catch that caught it before.
        $parent = new UserContext(fx_user('Pat', 'Parent'), false);
        try {
            LocationManagement::create($parent, 'Nope');
            $this->fail('a parent created a location');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(ForbiddenException::class, $e);
            $this->assertSame('Admins only', $e->getMessage());
        }
        try {
            LessonManagement::cancelLesson($this->admin, 424242, 'teacher');
            $this->fail('cancelled a lesson that is not there');
        } catch (InvalidArgumentException $e) {
            $this->assertInstanceOf(NotFoundException::class, $e);
        }
    }

    // ── Serializers ────────────────────────────────────────────────────────

    public function testSerializersNeverCarrySecrets(): void
    {
        $id = fx_user('Sam', 'Secret', ['email' => 'sam@example.org', 'password_hash' => 'HASH-THAT-MUST-NOT-LEAK']);
        pdo()->exec("UPDATE users SET email_verify_token = 'VERIFY-TOKEN', password_reset_token_hash = REPEAT('f', 64) WHERE id = {$id}");
        $user = UserManagement::findById($id);
        foreach ([ApiSerialize::user($user), ApiSerialize::person($user), ApiSerialize::studentForTeacher($user),
                  ApiSerialize::user(UserManagement::listUsers('Secret')[0])] as $out) {
            $json = json_encode($out);
            foreach (['HASH-THAT-MUST-NOT-LEAK', 'VERIFY-TOKEN', str_repeat('f', 64), 'password', 'token'] as $secret) {
                $this->assertStringNotContainsString($secret, $json);
            }
        }
        $this->assertTrue(ApiSerialize::user($user)['can_sign_in']);
        $this->assertFalse(ApiSerialize::user(UserManagement::findById(fx_user('No', 'Login')))['can_sign_in']);

        $made = ApiTokens::create($this->admin, 'Shown once');
        $listed = json_encode(ApiSerialize::token(ApiTokens::listForUser($this->admin->id)[0]));
        $this->assertStringNotContainsString($made['token'], $listed);
        $this->assertStringNotContainsString(hash('sha256', $made['token']), $listed);
    }

    public function testMoneyIsCentsAndTimesAreIso(): void
    {
        $semester = SemesterManagement::find(fx_semester($this->admin));
        $out = ApiSerialize::semester($semester, true);
        $this->assertSame(42000, $out['lesson_fee_30_minutes_cents']);
        $this->assertSame(3500, $out['registration_fee_cents']);
        $this->assertSame('Fall 2030', $out['label']);
        $this->assertArrayNotHasKey('lesson_fee_30_minutes_cents', ApiSerialize::semester($semester), 'fees are for admins');

        $this->assertNull(ApiSerialize::datetime(null));
        $this->assertStringStartsWith('2030-12-08T18:30:00', (string)ApiSerialize::datetime('2030-12-08 18:30:00'));
        $this->assertSame('18:30', ApiSerialize::time('18:30:00'));
        // API fees arrive as cents and are stored as the dollars the semester keeps, without a thousands comma.
        $this->assertSame('1234.50', ApiViews::semesterPricing(['lesson_fee_60_minutes_cents' => 123450])['lesson_fee_60_minutes']);
        $big = SemesterManagement::createSemester($this->admin, 'spring', 2031, '2031-02-01', '2031-05-30', ['lesson_fee_60_minutes' => '1,234.50']);
        $this->assertSame(123450, SemesterManagement::lessonFeeCents(SemesterManagement::find($big), 60));
    }

    // ── A request, end to end ──────────────────────────────────────────────

    public function testATokenActsAsItsOwnerWithinItsScopes(): void
    {
        $me = Api::call('auth/get_me', [], $this->token());
        $this->assertTrue($me['ok']);
        $this->assertSame($this->admin->id, $me['data']['user']['id']);
        $this->assertContains('admin', $me['data']['roles']);
        $this->assertSame('Full access', $me['data']['token']['access']);

        foreach ([['', 'not_authenticated'], ['wrong', 'not_authenticated']] as [$token, $code]) {
            $this->assertSame($code, Api::call('auth/get_me', [], $token)['error']['code']);
        }

        // A read-only token reads, and is told why it cannot write.
        $read = $this->token('read');
        $this->assertTrue(Api::call('locations/list_locations', [], $read)['ok']);
        $refused = Api::call('locations/create_location', ['name' => 'Annex'], $read);
        $this->assertSame('scope_required', $refused['error']['code']);
        $this->assertStringContainsString('semesters:write', $refused['error']['message']);
        $this->assertSame('scope_required', Api::call('sql/run_query', ['sql' => 'SELECT 1'], $read)['error']['code'], 'SQL is not part of read');
        $this->assertTrue(Api::call('sql/run_query', ['sql' => 'SELECT 1 AS one'], $this->token('read sql:read'))['ok']);

        // The logs are for developers, whatever the token's scopes.
        $this->assertSame('forbidden', Api::call('logs/list_activity', [], $this->token())['error']['code']);
        pdo()->exec('UPDATE users SET is_developer = 1 WHERE id = ' . $this->admin->id);
        $this->assertTrue(Api::call('logs/list_activity', [], $this->token())['ok']);

        // The wrong HTTP method is refused before anything runs.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->assertSame('not_found', Api::call('nope/nothing', [], $this->token())['error']['code']);

        // The list of endpoints is what this token may call.
        $all = Api::call('meta/list_endpoints', [], $this->token())['data']['endpoints'];
        $some = Api::call('meta/list_endpoints', [], $read)['data']['endpoints'];
        $this->assertCount(count(Api::registry()), $all);
        $this->assertNotContains('locations/create_location', array_column($some, 'endpoint'));
        $this->assertContains('locations/list_locations', array_column($some, 'endpoint'));
    }

    public function testTheActivityLogSaysHowAnActionArrivedAndTheRequestLogHasNoSecrets(): void
    {
        $made = ApiTokens::create($this->admin, 'Claude connector', 'header', '*');
        $token = $made['token'];

        LocationManagement::create($this->admin, 'By hand');                                    // a page (the tests run from the command line: cron)
        Api::call('locations/create_location', ['name' => 'By API'], $token);                   // a direct API call
        McpServer::callTool('create_location', ['name' => 'By agent'], $token);                 // an agent's tool call
        LocationManagement::create($this->admin, 'By hand again');                              // and the mark does not stick

        $rows = pdo()->query("SELECT via, api_token_id, user_id FROM activity_log WHERE action_type = 'location.created' ORDER BY id")->fetchAll();
        $this->assertSame(['cron', 'api', 'mcp', 'cron'], array_column($rows, 'via'));
        $this->assertSame([null, (int)$made['id'], (int)$made['id'], null], array_map(fn($r) => $r['api_token_id'] === null ? null : (int)$r['api_token_id'], $rows));
        $this->assertSame([$this->admin->id], array_values(array_unique(array_map('intval', array_column($rows, 'user_id')))), 'every one of them is the same person');

        $byAgent = ActivityLog::list(['via' => 'mcp']);
        $this->assertCount(1, $byAgent);
        $this->assertSame('Claude connector', $byAgent[0]['api_token_name']);
        $this->assertSame(1, ActivityLog::count(['via' => 'mcp']));
        // Only the API's front door sets the mark, and only to a value the log knows.
        ActivityLog::$via = 'nonsense';
        $this->assertSame('cron', ActivityLog::currentVia(), 'an unknown mark is ignored (the tests run from the command line)');
        ActivityLog::$via = null;

        $lines = array_map(fn($l) => json_decode($l, true), file($this->log));
        $this->assertSame(['ok', 'ok'], array_column($lines, 'status'));
        $this->assertSame([null, 'mcp'], array_map(fn($l) => $l['via'] ?? null, $lines));
        $this->assertSame((int)$made['id'], $lines[0]['token_id']);
        $this->assertStringNotContainsString($token, (string)file_get_contents($this->log));
        $this->assertStringNotContainsString('By API', (string)file_get_contents($this->log), 'no request bodies in the log');
    }

    public function testAMoneyWriteWithARequestIdPostsOnceHoweverOftenItIsSent(): void
    {
        $token = $this->token();
        $student = fx_student();
        $payment = ['student_user_id' => $student, 'amount_cents' => 5000, 'description' => 'Check #12', 'request_id' => 'check-12'];

        $first = Api::call('billing/record_payment', $payment, $token);
        $again = Api::call('billing/record_payment', $payment, $token);
        $this->assertTrue($first['ok']);
        $this->assertFalse($first['data']['replayed']);
        $this->assertTrue($again['data']['replayed']);
        $this->assertSame($first['data']['entry']['id'], $again['data']['entry']['id']);
        $this->assertSame(-5000, Billing::balanceForStudentCents($student), 'one payment, not two');

        // The same id with different contents is a mistake, not a retry.
        $different = Api::call('billing/record_payment', ['amount_cents' => 9999] + $payment, $token);
        $this->assertSame('conflict', $different['error']['code']);
        $this->assertSame(-5000, Billing::balanceForStudentCents($student));

        // A request that fails does not use up its id.
        $bad = Api::call('billing/record_payment', ['amount_cents' => 0, 'request_id' => 'check-13'] + $payment, $token);
        $this->assertSame('validation_failed', $bad['error']['code']);
        $this->assertTrue(Api::call('billing/record_payment', ['amount_cents' => 100, 'request_id' => 'check-13'] + $payment, $token)['ok']);
        $this->assertSame(-5100, Billing::balanceForStudentCents($student));

        // An id belongs to the person, so a renewed token still replays.
        $other = $this->token();
        $this->assertTrue(Api::call('billing/record_payment', $payment, $other)['data']['replayed']);
        $this->assertSame(-5100, Billing::balanceForStudentCents($student));
        $this->assertSame('bad_request', Api::call('billing/record_payment', array_diff_key($payment, ['request_id' => 1]), $token)['error']['code']);
    }

    public function testMoneyThatTheSiteReviewsMustComeWithTheReviewedTotal(): void
    {
        $token = $this->token();
        $teacher = fx_teacher();
        $student = fx_student();
        [$semesterId, $locationId, , $day] = fx_semester_with_dates($this->admin, $teacher, date('Y-m-d', strtotime('+10 days')), 4);

        $created = Api::call('reservations/create_reservation', ['semester_id' => $semesterId, 'student_user_id' => $student, 'teacher_user_id' => $teacher,
            'location_id' => $locationId, 'day_of_week' => $day, 'start_time' => '10:00'], $token);
        $this->assertTrue($created['ok'], json_encode($created));
        $id = $created['data']['reservation']['id'];
        $this->assertSame('pending_reach_out', $created['data']['reservation']['status'], 'the API never creates a reservation confirmed');
        $this->assertSame(0, Billing::balanceForStudentCents($student));

        $review = Api::call('reservations/preview_reservation_status', ['id' => $id, 'status' => 'confirmed'], $token)['data']['review'];
        $this->assertSame(50 * 100 + 300 * 100 + 25 * 100, $review['expected_total_cents'], 'registration + lessons + recital');
        $this->assertSame(0, Billing::balanceForStudentCents($student), 'a preview posts nothing');

        // Without the total, or with the wrong one, nothing happens.
        $this->assertSame('bad_request', Api::call('reservations/set_reservation_status', ['id' => $id, 'status' => 'confirmed'], $token)['error']['code']);
        $wrong = Api::call('reservations/set_reservation_status', ['id' => $id, 'status' => 'confirmed', 'expected_total_cents' => 100], $token);
        $this->assertSame('conflict', $wrong['error']['code']);
        $this->assertStringContainsString('$375.00', $wrong['error']['message']);
        $this->assertSame('pending_reach_out', ReservationManagement::findReservation($id)['status']);
        $this->assertSame(0, Billing::balanceForStudentCents($student));

        // Asking for the installment fee changes the total, so the old total no longer confirms.
        $withFee = Api::call('reservations/preview_reservation_status', ['id' => $id, 'status' => 'confirmed', 'include_installment_fee' => 1], $token)['data']['review'];
        $this->assertSame(37500 + 2500, $withFee['expected_total_cents']);
        $this->assertSame('conflict', Api::call('reservations/set_reservation_status',
            ['id' => $id, 'status' => 'confirmed', 'include_installment_fee' => 1, 'expected_total_cents' => 37500], $token)['error']['code']);

        $done = Api::call('reservations/set_reservation_status', ['id' => $id, 'status' => 'confirmed', 'expected_total_cents' => 37500], $token);
        $this->assertTrue($done['ok'], json_encode($done));
        $this->assertSame(37500, $done['data']['student_balance_cents']);
        $this->assertSame(4, $done['data']['lesson_counts']['lessons_total']);

        // Deleting it reverses the charges, and that is reviewed the same way.
        $delete = Api::call('reservations/preview_reservation_delete', ['id' => $id], $token)['data']['review'];
        $this->assertSame('reversal', $delete['kind']);
        $this->assertSame(37500, $delete['expected_total_cents']);
        $this->assertSame('conflict', Api::call('reservations/delete_reservation', ['id' => $id, 'expected_total_cents' => 0], $token)['error']['code']);
        $this->assertTrue(Api::call('reservations/delete_reservation', ['id' => $id, 'expected_total_cents' => 37500], $token)['ok']);
        $this->assertSame(0, Billing::balanceForStudentCents($student));
    }
}
