<?php

namespace Ably\LaravelBroadcaster\Tests;

use Ably\LaravelBroadcaster\AblyBroadcaster;
use Ably\LaravelBroadcaster\Utils;
use Ably\PubSub\PubSubHttpClient;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Mockery as m;

/**
 * Identities that share a guest clientId (users whose broadcast identifier is null, and guests) must not inherit
 * the private and presence capabilities of the token another identity presents.
 */
class GuestIdentityChannelClaimsTest extends TestCase
{
    private $broadcaster;

    protected function setUp(): void
    {
        parent::setUp();

        $ably = m::mock(PubSubHttpClient::class, ['abcd:efgh']);
        $ably->shouldReceive('time')->zeroOrMoreTimes()->andReturn(time() * 1000);

        $this->broadcaster = new AblyBroadcaster($ably, []);
        $this->broadcaster->channel('secret', function ($user) {
            return in_array('secret', $user->allow, true);
        });
        $this->broadcaster->channel('other', function ($user) {
            return in_array('other', $user->allow, true);
        });
        $this->broadcaster->channel('room', function ($user) {
            return in_array('room', $user->allow, true) ? ['id' => 'u', 'info' => ['name' => 'user']] : false;
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        m::close();
    }

    public function testNullIdUserDoesNotInheritPrivateClaimOnPublicChannelRequest()
    {
        $session = $this->newSession();
        $tokenOfA = $this->authenticate($this->user(null, ['secret']), 'private:secret', null, $session)['token'];

        $claims = $this->authenticate($this->user(null, []), 'public:test', $tokenOfA, $session)['claims'];

        self::assertSame([], $this->guardedClaims($claims));
    }

    public function testNullIdUserDoesNotInheritPrivateClaimOnOwnPrivateChannelRequest()
    {
        $session = $this->newSession();
        $tokenOfA = $this->authenticate($this->user(null, ['secret']), 'private:secret', null, $session)['token'];

        $claims = $this->authenticate($this->user(null, ['other']), 'private:other', $tokenOfA, $session)['claims'];

        self::assertSame(['private:other'], $this->guardedClaims($claims));
    }

    public function testNullIdUserDoesNotInheritPresenceClaim()
    {
        $session = $this->newSession();
        $tokenOfA = $this->authenticate($this->user(null, ['room']), 'presence:room', null, $session)['token'];

        $claims = $this->authenticate($this->user(null, []), 'public:test', $tokenOfA, $session)['claims'];
        self::assertSame([], $this->guardedClaims($claims));

        $claims = $this->authenticate($this->user(null, ['other']), 'private:other', $tokenOfA, $session)['claims'];
        self::assertSame(['private:other'], $this->guardedClaims($claims));
    }

    public function testNullIdUserKeepsOnlyTheClaimsItIsAllowedOnWhenTokenHasPrivateAndPresenceClaims()
    {
        $session = $this->newSession();
        $userA = $this->user(null, ['secret', 'room']);
        $token = $this->authenticate($userA, 'private:secret', null, $session)['token'];
        $token = $this->authenticate($userA, 'presence:room', $token, $session)['token'];

        $claims = $this->authenticate($this->user(null, ['secret']), 'public:test', $token, $session)['claims'];
        self::assertSame(['private:secret'], $this->guardedClaims($claims));

        $claims = $this->authenticate($this->user(null, ['room']), 'public:test', $token, $session)['claims'];
        self::assertSame(['presence:room'], $this->guardedClaims($claims));

        $claims = $this->authenticate($this->user(null, ['other']), 'private:other', $token, $session)['claims'];
        self::assertSame(['private:other'], $this->guardedClaims($claims));
    }

    public function testGuestAfterLogoutWithoutSessionInvalidationDoesNotInheritClaims()
    {
        $session = $this->newSession();
        $userA = $this->user(null, ['secret', 'room']);
        $token = $this->authenticate($userA, 'private:secret', null, $session)['token'];
        $token = $this->authenticate($userA, 'presence:room', $token, $session)['token'];

        $claims = $this->authenticate(null, 'public:test', $token, $session)['claims'];

        self::assertSame([], $this->guardedClaims($claims));
    }

    public function testNullIdUserDoesNotInheritClaimsOnStatelessRoute()
    {
        $tokenOfA = $this->authenticate($this->user(null, ['secret']), 'private:secret', null, null)['token'];

        $claims = $this->authenticate($this->user(null, []), 'public:test', $tokenOfA, null)['claims'];

        self::assertSame([], $this->guardedClaims($claims));
    }

    public function testGuestClientIdStaysTheSameWhenIdentityChangesWithinSession()
    {
        $session = $this->newSession();
        $resultOfA = $this->authenticate($this->user(null, ['secret']), 'private:secret', null, $session);
        $resultOfB = $this->authenticate($this->user(null, []), 'public:test', $resultOfA['token'], $session);
        $resultOfGuest = $this->authenticate(null, 'public:test', $resultOfB['token'], $session);

        self::assertSame($resultOfA['clientId'], $resultOfB['clientId']);
        self::assertSame($resultOfA['clientId'], $resultOfGuest['clientId']);
        self::assertSame($resultOfA['clientId'], $session->get('ably_guest_client_id'));
    }

    public function testNullIdUserKeepsOwnClaimsAndTokenExpiryAcrossChannelRequests()
    {
        $session = $this->newSession();
        $user = $this->user(null, ['secret', 'room', 'other']);
        $first = $this->authenticate($user, 'private:secret', null, $session);
        $second = $this->authenticate($user, 'presence:room', $first['token'], $session);
        $third = $this->authenticate($user, 'private:other', $second['token'], $session);
        $fourth = $this->authenticate($user, 'public:test', $third['token'], $session);

        self::assertEqualsCanonicalizing(['private:secret', 'presence:room', 'private:other'], $this->guardedClaims($third['claims']));
        self::assertEqualsCanonicalizing(['private:secret', 'presence:room', 'private:other'], $this->guardedClaims($fourth['claims']));
        self::assertSame($first['payload']['exp'], $fourth['payload']['exp']);
        self::assertSame($first['payload']['iat'], $fourth['payload']['iat']);
    }

    public function testRenewalWithoutChannelNameStillReChecksClaims()
    {
        $session = $this->newSession();
        $user = $this->user(null, ['secret', 'room']);
        $token = $this->authenticate($user, 'private:secret', null, $session)['token'];
        $token = $this->authenticate($user, 'presence:room', $token, $session)['token'];

        $renewedBySameUser = $this->authenticate($user, null, $token, $session);
        self::assertEqualsCanonicalizing(['private:secret', 'presence:room'], $this->guardedClaims($renewedBySameUser['claims']));

        $renewedByOtherUser = $this->authenticate($this->user(null, ['secret']), null, $token, $session);
        self::assertSame(['private:secret'], $this->guardedClaims($renewedByOtherUser['claims']));

        $renewedByGuest = $this->authenticate(null, null, $token, $session);
        self::assertSame([], $this->guardedClaims($renewedByGuest['claims']));
    }

    public function testUsersWithEmptyBroadcastIdentifierDoNotInheritClaims()
    {
        foreach (['', false] as $emptyId) {
            $session = $this->newSession();
            $tokenOfA = $this->authenticate($this->user($emptyId, ['secret']), 'private:secret', null, $session)['token'];

            $claims = $this->authenticate($this->user($emptyId, []), 'public:test', $tokenOfA, $session)['claims'];

            self::assertSame([], $this->guardedClaims($claims));
        }
    }

    public function testUserWithRealIdKeepsClaimsOfOwnTokenAndDoesNotInheritFromOtherIds()
    {
        $session = $this->newSession();
        $userA = $this->user(5, ['secret', 'room']);
        $first = $this->authenticate($userA, 'private:secret', null, $session);
        $second = $this->authenticate($userA, 'presence:room', $first['token'], $session);
        $third = $this->authenticate($userA, 'public:test', $second['token'], $session);

        self::assertSame('5', $third['clientId']);
        self::assertEqualsCanonicalizing(['private:secret', 'presence:room'], $this->guardedClaims($third['claims']));
        self::assertSame($first['payload']['exp'], $third['payload']['exp']);

        $otherId = $this->authenticate($this->user(6, []), 'public:test', $second['token'], $session);
        self::assertSame('6', $otherId['clientId']);
        self::assertSame([], $this->guardedClaims($otherId['claims']));

        $nullId = $this->authenticate($this->user(null, []), 'public:test', $second['token'], $session);
        self::assertSame([], $this->guardedClaims($nullId['claims']));
    }

    private function user($id, array $allow)
    {
        return new class($id, $allow)
        {
            public $allow;

            private $id;

            public function __construct($id, $allow)
            {
                $this->id = $id;
                $this->allow = $allow;
            }

            public function getAuthIdentifierForBroadcasting()
            {
                return $this->id;
            }
        };
    }

    private function newSession()
    {
        $session = new Store('test', new ArraySessionHandler(10));
        $session->start();

        return $session;
    }

    /**
     * @return array token, payload, claims (the decoded capability) and clientId of the signed token
     */
    private function authenticate($user, $channelName, $token, $session)
    {
        $request = Request::create('/broadcasting/auth', 'POST', array_filter(['channel_name' => $channelName, 'token' => $token]));
        if ($session) {
            $request->setLaravelSession($session);
        }
        $request->setUserResolver(function () use ($user) {
            return $user;
        });

        $signedToken = $this->broadcaster->auth($request)['token'];
        $payload = Utils::parseJwt($signedToken)['payload'];

        return [
            'token' => $signedToken,
            'payload' => $payload,
            'claims' => json_decode($payload['x-ably-capability'], true),
            'clientId' => $payload['x-ably-clientId'],
        ];
    }

    private function guardedClaims(array $claims)
    {
        return array_values(array_filter(array_keys($claims), function ($channel) {
            return strpos($channel, 'private:') === 0 || strpos($channel, 'presence:') === 0;
        }));
    }
}
