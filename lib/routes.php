<?php

use Kirby\Cms\App as Kirby;
use Kirby\Exception\Exception;
use Kirby\Http\Remote;
use Kirby\Http\Response;
//use Kirby\Toolkit\A;
use Scottboms\Etsy\EtsyClient;

return [
	/**
	 * start OAuth (PKCE)
	 */
	[
		'pattern' => 'etsy/oauth/start',
		'method'  => 'GET',
		'action'  => function () {
			$opts     = option('scottboms.etsy-sdk') ?? [];
			$clientId = $opts['clientId'] ?? '';
			// where etsy will send users back to (must be registered with etsy)
			$redirectUri = $opts['redirectUri'] ?? url('etsy/oauth/callback');
			if ($clientId === '' || $redirectUri === '') {
				return Response::json([
					'error' => 'Missing clientId or redirectUri in scottboms.etsy-sdk options.'
				], 500);
			}

			// default scopes (space-separated per etsy docs)
			$scopesCfg = $opts['scopes'] ?? ['listings_r', 'profile_r', 'shops_r'];
			$scopes    = is_array($scopesCfg) ? implode(' ', $scopesCfg) : $scopesCfg;

			// --- PKCE: verifier + challenge (S256) ---
			$verifier  = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
			$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

			// CSRF state
			$state = bin2hex(random_bytes(16));

			// persist minimal oauth context in your namespaced cache
			$cache = EtsyClient::cache();
			$cache->set('oauth:' . $state, [
				'verifier'     => $verifier,
				'redirect_uri' => $redirectUri,
				'scopes'       => $scopes,
				'created'      => time(),
			], 600); // 10 min TTL

			// etsy v3 authorization URL
			// https://www.etsy.com/oauth/connect
			$authUrl = 'https://www.etsy.com/oauth/connect?' . http_build_query([
				'response_type'         => 'code',
				'client_id'             => $clientId,
				'redirect_uri'          => $redirectUri,
				'scope'                 => $scopes,
				'state'                 => $state,
				'code_challenge'        => $challenge,
				'code_challenge_method' => 'S256',
			]);

			return go($authUrl); // Kirby helper for 302 redirect
		}
	],


	/**
	 * OAuth callback (exchange code for tokens)
	 */
	[
		'pattern' => 'etsy/oauth/callback',
		'method'  => 'GET',
		'action'  => function () {
			// config
			$opts         = option('scottboms.etsy-sdk') ?? [];
			$clientId     = $opts['clientId'] ?? '';
			$redirectUri  = $opts['redirectUri'] ?? url('etsy/oauth/callback');
			$cacheKey     = $opts['cacheKey']  ?? 'tokens';
			$redirectDone = $opts['postAuthRedirect'] ?? '/shop'; // where to go after auth

			// params from Etsy
			$code  = get('code', '');
			$state = get('state', '');

			if ($clientId === '' || $redirectUri === '') {
				return Response::json(['error' => 'Missing clientId/redirectUri in scottboms.etsy-sdk options.'], 500);
			}
			if ($code === '' || $state === '') {
				return Response::json(['error' => 'Missing OAuth code or state.'], 400);
			}

			// load cached PKCE + state (set in /etsy/oauth/start)
			$cache   = EtsyClient::cache();
			$ctxKey  = 'oauth:' . $state;
			$ctx     = $cache->get($ctxKey);

			if (!is_array($ctx) || empty($ctx['verifier'])) {
				return Response::json(['error' => 'Invalid or expired OAuth state. Start again.'], 400);
			}

			$verifier    = $ctx['verifier'];
			$redirectUri = $ctx['redirect_uri'] ?? $redirectUri; // trust the one we stored
			$scopesStr   = $ctx['scopes'] ?? '';

			// exchange code -> tokens (Authorization Code + PKCE)
			// POST https://api.etsy.com/v3/public/oauth/token
			$resp = Remote::post('https://api.etsy.com/v3/public/oauth/token', [
				'headers' => [
					'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
					'Accept'       => 'application/json',
				],
				'data'    => http_build_query([
					'grant_type'   => 'authorization_code',
					'client_id'    => $clientId,
					'redirect_uri' => $redirectUri,
					'code'         => $code,
					'code_verifier'=> $verifier,
				]),
				'timeout' => 30,
			]);

			if ($resp->code() < 200 || $resp->code() >= 300) {
				// include etsy error body to help debugging
				return new Response((string)$resp->content(), 'application/json', $resp->code());
			}

			$payload = json_decode((string)$resp->content(), true) ?: [];
			$access  = $payload['access_token'] ?? '';
			$refresh = $payload['refresh_token'] ?? '';
			$expires = $payload['expires_in'] ?? 3600;
			$scopes  = $payload['scope'] ?? $scopesStr; // etsy may echo scopes as space-delimited

			if ($access === '' || $refresh === '') {
				return Response::json(['error' => 'Token exchange failed: missing access/refresh token.'], 500);
			}

			// persist tokens
			$now = time();
			$cache->set($cacheKey, [
				'access_token'  => $access,
				'refresh_token' => $refresh,
				'expires_at'    => $now + max(60, $expires),
				'scopes'        => is_array($scopes) ? $scopes : array_values(array_filter(explode(' ', $scopes))),
				'created_at'    => $now,
			]);

			// cleanup state
			$cache->remove($ctxKey);

			// eagerly resolve & cache shop_id once authenticated
			try {
				EtsyClient::resolveShopId(null);
			} catch (\Throwable $e) {
				// non-fatal; ignore and continue
			}

			// done
			return go($redirectDone);
		}
	],


	/**
	 * get all shops from account
	 * @param client_id
	 * @return Array
	 */
	[
		'pattern' => 'etsy/shops',
		'method'  => 'GET',
		'action'  => function () {
			// must be authenticated
			$client = EtsyClient::client();
			if (!$client) {
				return Response::json([
					'authorized' => false,
					'error'      => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			try {
				// who am I?
				$meResp = Remote::get('https://openapi.etsy.com/v3/application/users/me', [
					'headers' => $client['headers'],
					'timeout' => 30,
				]);

				if ($meResp->code() < 200 || $meResp->code() >= 300) {
					return new Response($meResp->content(), 'application/json', $meResp->code());
				}

				$meData = json_decode($meResp->content(), true) ?: [];
				$userId = $meData['user_id'] ?? 0;
				if ($userId <= 0) {
					return Response::json(['error' => 'Could not determine authenticated user_id.'], 500);
				}

				// fetch shops for this user
				$shopsResp = Remote::get("https://openapi.etsy.com/v3/application/users/{$userId}/shops", [
					'headers' => $client['headers'],
					'timeout' => 30,
				]);

				if ($shopsResp->code() < 200 || $shopsResp->code() >= 300) {
					return new Response($shopsResp->content(), 'application/json', $shopsResp->code());
				}

				$shopsData = json_decode($shopsResp->content(), true) ?: [];

				// normalize to a simple list of shops
				$shops = [];
				if (isset($shopsData['results']) && is_array($shopsData['results'])) {
					$shops = $shopsData['results'];
				} elseif (is_array($shopsData) && array_is_list($shopsData)) {
					$shops = $shopsData;
				} elseif (!empty($shopsData)) {
					$shops = [$shopsData];
				}

				// cache primary shop_id for later use
				$primaryShopId = $shops[0]['shop_id'] ?? 0;
				if ($primaryShopId > 0) {
					EtsyClient::cache()->set('shop_id', $primaryShopId);
				}

				return Response::json([
					'authorized' => true,
					'count'      => count($shops),
					'shops'      => $shops,
					'shop_id'    => $primaryShopId,
				], 200);

			} catch (\Throwable $e) {
				return Response::json([
					'error' => 'Failed to fetch shops from Etsy: ' . $e->getMessage(),
				], 500);
			}
		}
	],


	/**
	 * GET /etsy/products
	 * calls api v3 directly, returns json
	 * optional query params are forwarded (e.g. ?limit=25&state=active)
	 */
	[
		'pattern' => 'etsy/products',
		'method'  => 'GET',
		'action'  => function () {
			if (!EtsyClient::client()) {
				return Response::json([
					'authorized' => false,
					'error'      => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			// forward etsy query params incl. images toggle
			$query = $_GET ?? [];

			// default to including images unless explicitly disabled (?images=0)
			$imagesOn = !in_array(strtolower($query['images'] ?? '1'), ['0','false','no'], true);
			unset($query['images']); // not an etsy param

			if ($imagesOn && !isset($query['includes'])) {
				$query['includes'] = 'images';
			}

			// use the /listings/active endpoint if you pass ?active=1
			$useActive = in_array(strtolower($query['active'] ?? '0'), ['1','true','yes'], true);
			unset($query['active']); // not an Etsy param

			// GET /v3/application/shops/{shop_id}/listings[ /active ]
			$result = EtsyClient::getListingsByShop(null, $query, $useActive);

			// return json
			return new Response(
				$result['body'],
				'application/json',
				$result['status'],
				['Cache-Control' => 'no-store']
			);
		}
	],


	/**
	 * debug/utility route
	 * show token status (do not expose publicly)
	 */
	[
		'pattern' => 'etsy/oauth/status',
		'action'  => function () {
			$cache   = EtsyClient::cache();
			$opts    = option('scottboms.etsy-sdk');
			$cacheKey = $opts['cacheKey'] ?? 'tokens';
			$data    = $cache->get($cacheKey);

			if (!$data) {
				return Response::json(['authorized' => false]);
			}

			return Response::json([
				'authorized'   => true,
				'expires_at'   => $data['expires_at'] ?? null,
				'scopes'       => $data['scopes'] ?? [],
				'has_refresh'  => !empty($data['refresh_token']),
			]);
		}
	],

];
