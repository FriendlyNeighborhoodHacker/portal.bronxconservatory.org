<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../www/lib/ApiTokens.php';

/**
 * API tokens (docs/api-spec.md §2): a token belongs to a real person, who
 * makes it themselves; it is read-only unless full access is chosen; and a
 * connector token (the only kind accepted in a URL) always expires.
 */
final class ApiTokensTest extends TestCase
{
    private UserContext $admin;

    protected function setUp(): void
    {
        test_reset_all();
        $this->admin = fx_admin_ctx();
    }

    public function testATokenIsMadeForYourselfReadOnlyByDefaultAndStoredOnlyAsAHash(): void
    {
        $made = ApiTokens::create($this->admin, '  Claude connector ');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $made['token']);

        $row = pdo()->query('SELECT * FROM api_tokens WHERE id = ' . (int)$made['id'])->fetch();
        $this->assertSame($this->admin->id, (int)$row['user_id']);
        $this->assertSame('Claude connector', $row['name']);
        $this->assertSame('header', $row['kind']);
        $this->assertSame('read', $row['scopes'], 'read only unless full access is chosen');
        $this->assertNull($row['expires_at']);
        $this->assertSame(hash('sha256', $made['token']), $row['token_hash']);
        $this->assertStringNotContainsString($made['token'], json_encode($row), 'the token itself is never stored');
        $this->assertArrayNotHasKey('token_hash', ApiTokens::find($made['id']));

        $found = ApiTokens::findValidByToken($made['token']);
        $this->assertSame($this->admin->id, (int)$found['user']['id']);
        $this->assertSame((int)$made['id'], (int)$found['token']['id']);
        $this->assertNull(ApiTokens::findValidByToken('not-a-token'));
        $this->assertNull(ApiTokens::findValidByToken(''));

        $log = pdo()->query("SELECT json_metadata FROM activity_log WHERE action_type = 'api_token.create'")->fetchColumn();
        $this->assertStringNotContainsString($made['token'], (string)$log);
    }

    public function testOnlyPeopleWhoMayHaveTokensCanMakeThem(): void
    {
        // Admins only, to begin with (ApiTokens::mayHaveTokens is the one place that says so).
        foreach ([new UserContext(fx_teacher(), false), new UserContext(fx_student(), false), null] as $ctx) {
            try {
                ApiTokens::create($ctx, 'nope');
                $this->fail('a token was made for someone who may not have one');
            } catch (ForbiddenException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(0, (int)pdo()->query('SELECT COUNT(*) FROM api_tokens')->fetchColumn());
    }

    public function testNameKindAndScopesAreChecked(): void
    {
        foreach ([['', 'header', 'read', 'name'], ['x', 'cookie', 'read', 'kind'], ['x', 'header', 'everything', 'Unknown scope'], ['x', 'header', [], 'Choose what']] as [$name, $kind, $scopes, $why]) {
            try {
                ApiTokens::create($this->admin, $name, $kind, $scopes);
                $this->fail("accepted: {$why}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsStringIgnoringCase($why, $e->getMessage());
            }
        }
        $this->assertSame('*', ApiTokens::normalizeScopes(['read', '*']));
        $this->assertSame('read sql:read', ApiTokens::normalizeScopes('sql:read, read'), 'kept in the order the scopes are listed in');
        $this->assertSame('Read only + SQL', ApiTokens::describeScopes('read sql:read'));
        $this->assertSame('Full access', ApiTokens::describeScopes('*'));
    }

    public function testScopesNarrowATokenAndNeverWidenIt(): void
    {
        $this->assertTrue(ApiTokens::scopesAllow('*', 'billing:write'));
        $this->assertTrue(ApiTokens::scopesAllow('read', 'read'));
        $this->assertFalse(ApiTokens::scopesAllow('read', 'schedule:write'));
        $this->assertFalse(ApiTokens::scopesAllow('read', 'sql:read'), 'SQL is its own choice, not part of read');
        $this->assertTrue(ApiTokens::scopesAllow('read leads:write billing:write', 'leads:write+billing:write'));
        $this->assertFalse(ApiTokens::scopesAllow('read leads:write', 'leads:write+billing:write'), 'a+b needs both');
    }

    public function testAConnectorTokenAlwaysExpiresAndIsTheOnlyKindAcceptedInAUrl(): void
    {
        $connector = ApiTokens::create($this->admin, 'Connector', 'url');
        $row = ApiTokens::find($connector['id']);
        $days = (strtotime((string)$row['expires_at']) - strtotime((string)$row['created_at'])) / 86400;
        $this->assertEqualsWithDelta(ApiTokens::URL_TOKEN_DEFAULT_DAYS, $days, 0.01, '30 days when no expiry is asked for');

        try {
            ApiTokens::create($this->admin, 'Too long', 'url', 'read', date('Y-m-d H:i:s', time() + 200 * 86400));
            $this->fail('a connector token was given 200 days');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('90 days', $e->getMessage());
        }

        $header = ApiTokens::create($this->admin, 'Header');
        $this->assertNotNull(ApiTokens::findValidByToken($connector['token'], true));
        $this->assertNull(ApiTokens::findValidByToken($header['token'], true), 'a header token put in a URL is refused, so the URL door weakens nothing else');
        $this->assertNotNull(ApiTokens::findValidByToken($connector['token']), 'a connector token may also be sent as a header');
    }

    public function testAnExpiryMustBeInTheFutureAndAnExpiredTokenStopsWorking(): void
    {
        try {
            ApiTokens::create($this->admin, 'Past', 'header', 'read', '2020-01-01');
            $this->fail('accepted a past expiry');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }
        $made = ApiTokens::create($this->admin, 'Short', 'header', 'read', date('Y-m-d', time() + 86400));
        $this->assertNotNull(ApiTokens::findValidByToken($made['token']));
        pdo()->exec('UPDATE api_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = ' . (int)$made['id']);
        $this->assertNull(ApiTokens::findValidByToken($made['token']));
    }

    public function testATokenStopsWorkingWhenItsOwnerIsDeletedOrIsNoLongerAnAdmin(): void
    {
        $made = ApiTokens::create($this->admin, 'Mine', 'header', '*');
        $this->assertNotNull(ApiTokens::findValidByToken($made['token']));

        pdo()->exec('UPDATE users SET is_admin = 0 WHERE id = ' . $this->admin->id);
        $this->assertNull(ApiTokens::findValidByToken($made['token']), 'no longer an admin');
        pdo()->exec('UPDATE users SET is_admin = 1, is_deleted = 1 WHERE id = ' . $this->admin->id);
        $this->assertNull(ApiTokens::findValidByToken($made['token']), 'deleted');
        pdo()->exec('UPDATE users SET is_deleted = 0 WHERE id = ' . $this->admin->id);
        $this->assertNotNull(ApiTokens::findValidByToken($made['token']));
    }

    public function testRenewingReplacesATokenWithOneOfTheSameKindAndScopes(): void
    {
        $old = ApiTokens::create($this->admin, 'Connector', 'url', 'read sql:read', date('Y-m-d H:i:s', time() + 7 * 86400));
        $new = ApiTokens::renew($this->admin, $old['id']);

        $this->assertNotSame($old['token'], $new['token']);
        $this->assertNull(ApiTokens::findValidByToken($old['token']), 'the old one stops working at once');
        $row = ApiTokens::findValidByToken($new['token'], true)['token'];
        $this->assertSame(['Connector', 'url', 'read sql:read'], [$row['name'], $row['kind'], $row['scopes']]);
        // Measured on the database's clock, which is the one the expiry is kept on.
        $days = (int)pdo()->query('SELECT TIMESTAMPDIFF(SECOND, NOW(), expires_at) FROM api_tokens WHERE id = ' . (int)$row['id'])->fetchColumn() / 86400;
        $this->assertEqualsWithDelta(7, $days, 0.1, 'it lasts as long as the old one was made to');

        // Not somebody else's, and not one that was revoked.
        $other = new UserContext(fx_user('Olive', 'Other', ['is_admin' => true]), true);
        foreach ([[$other, $new['id'], NotFoundException::class], [$this->admin, $old['id'], InvalidArgumentException::class]] as [$ctx, $id, $class]) {
            try {
                ApiTokens::renew($ctx, $id);
                $this->fail('renewed');
            } catch (\Throwable $e) {
                $this->assertInstanceOf($class, $e);
            }
        }
    }

    public function testYouRevokeYourOwnAndADeveloperRevokesAnyones(): void
    {
        $mine = ApiTokens::create($this->admin, 'Mine');
        $otherAdmin = new UserContext(fx_user('Olive', 'Other', ['is_admin' => true]), true);
        $developer = new UserContext(fx_user('Dev', 'Eloper', ['is_admin' => true]), true);
        pdo()->exec('UPDATE users SET is_developer = 1 WHERE id = ' . $developer->id);

        try {
            ApiTokens::revoke($otherAdmin, $mine['id']);
            $this->fail('another admin revoked my token');
        } catch (ForbiddenException $e) {
            $this->assertNotNull(ApiTokens::findValidByToken($mine['token']));
        }
        try {
            ApiTokens::listAll($otherAdmin);
            $this->fail('an admin who is not a developer listed every token');
        } catch (ForbiddenException $e) {
        }
        $this->assertCount(1, ApiTokens::listAll($developer));

        ApiTokens::revoke($developer, $mine['id']);
        $this->assertNull(ApiTokens::findValidByToken($mine['token']));

        $second = ApiTokens::create($this->admin, 'Second');
        ApiTokens::revoke($this->admin, $second['id']);
        $this->assertNull(ApiTokens::findValidByToken($second['token']));
        $listed = ApiTokens::listForUser($this->admin->id);
        $this->assertCount(2, $listed);
        $this->assertSame([0, 0], array_map(fn($t) => (int)$t['is_active'], $listed));
    }
}
