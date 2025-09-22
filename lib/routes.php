<?php

use Etsy\Etsy;
use Etsy\OAuth\Client as EtsyOAuthClient;
use Etsy\Resources\User;
use Etsy\Resources\Shop;
use Etsy\Resources\Listing;
use Etsy\Resources\ListingImage;
use Kirby\Cms\App as Kirby;
use Kirby\Exception\Exception;
use Kirby\Http\Response;
use Kirby\Toolkit\A;
use Scottboms\EtsySDK\EtsyAuth;
use Scottboms\EtsySDK\ShopService;

return [
	/**
	 * start OAuth (PKCE)
	 */
	[
		'pattern' => 'etsy/oauth/start',
		'action'  => function () {
			$kirby   = kirby();
			$opts    = $kirby->option('scottboms.etsy-sdk');
			$clientId    = $opts['clientId'] ?? '';
			$redirectUri = $opts['redirectUri'] ?? '';
			$scopes      = $opts['scopes'] ?? [];

			if ($clientId === '' || $redirectUri === '') {
				throw new Exception('Etsy clientId and redirectUri must be configured.');
			}

			$oauth = new EtsyOAuthClient($clientId);

			// PKCE (verifier + challenge), plus CSRF nonce/state
			$pkce = $oauth->generateChallengeCode();

			// handle both numeric and associative returns
			$verifier  = $pkce[0] ?? $pkce['verifier'] ?? null;
			$challenge = $pkce[1] ?? $pkce['code_challenge'] ?? $pkce['challenge'] ?? null;

			if (!$verifier || !$challenge) {
				etsy_log('auth-start-pkce-error', [
					'returned' => is_array($pkce) ? array_keys($pkce) : gettype($pkce)
				]);
				throw new Exception('Failed to generate PKCE verifier/challenge from SDK.');
			}
			$nonce = $oauth->createNonce(); // CSRF state

			// stash for callback verification
			$session = $kirby->session();
			$session->set('etsy.oauth.verifier', $verifier);
			$session->set('etsy.oauth.nonce', $nonce);

			// build authorization url
			$authUrl = $oauth->getAuthorizationUrl(
				$redirectUri,
				$scopes,
				$challenge,
				$nonce
			); // redirect to etsy's auth page

			return Response::redirect($authUrl, 302);
		}
	],


	/**
	 * OAuth callback (exchange code for tokens)
	 */
	[
		'pattern' => 'etsy/oauth/callback',
		'method'  => 'GET',
		'action'  => function () {
			$kirby   = kirby();
			$opts    = $kirby->option('scottboms.etsy-sdk');
			$clientId    = $opts['clientId'] ?? '';
			$redirectUri = $opts['redirectUri'] ?? '';
			$cacheKey    = $opts['cacheKey'] ?? 'tokens';

			$code  = get('code', '');
			$state = get('state', '');

			if ($clientId === '' || $redirectUri === '') {
				throw new Exception('Etsy clientId and redirectUri must be configured.');
			}
			if ($code === '' || $state === '') {
				throw new Exception('Missing OAuth code or state.');
			}

			$session   = $kirby->session();
			$verifier  = $session->get('etsy.oauth.verifier') ?? '';
			$nonce     = $session->get('etsy.oauth.nonce') ?? '';

			// basic CSRF check
			if ($nonce === '' || !hash_equals($nonce, $state)) {
				throw new Exception('Invalid OAuth state (nonce) received.');
			}
			// exchange code -> (access_token, refresh_token)
			$oauth = new EtsyOAuthClient($clientId);

			// sdk call: requestAccessToken($redirect_uri, $code, $verifier)
			$raw = $oauth->requestAccessToken($redirectUri, $code, $verifier);

			// safely extract tokens from different possible shapes
			$accessToken  = null;
			$refreshToken = null;

			if (is_array($raw)) {
			  // numeric or associative array
			  $accessToken  = $raw[0]                ?? $raw['access_token']  ?? $raw['accessToken']  ?? null;
			  $refreshToken = $raw[1]                ?? $raw['refresh_token'] ?? $raw['refreshToken'] ?? null;
			} elseif (is_object($raw)) {
			  // common property names
			  $accessToken  = $raw->access_token  ?? $raw->accessToken  ?? null;
			  $refreshToken = $raw->refresh_token ?? $raw->refreshToken ?? null;
			}

			if (!$accessToken || !$refreshToken) {
			  throw new Exception('Failed to parse access/refresh tokens from SDK response.');
			}

			// access tokens are valid for ~1 hour; keep both and record an expiry
			$now        = time();
			$expiresAt  = $now + 3600;

			EtsyAuth::cache()->set($cacheKey, [
				'access_token'  => $accessToken,
				'refresh_token' => $refreshToken,
				'expires_at'    => $expiresAt,
				'scopes'        => array_values($opts['scopes']),
				'created_at'    => $now,
			]);

			// clean up session secrets
			$session->remove('etsy.oauth.verifier');
			$session->remove('etsy.oauth.nonce');

			// redirect somewhere useful
			return go('/panel');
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
			$etsy = EtsyAuth::client();
			if (!$etsy) {
				return Response::json([
					'authorized' => false,
					'error'      => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			try {
				// resources helper to get userId
				$me = \Etsy\Resources\User::me();
				$userId = $me->user_id ?? null;

				if (!$userId) {
					return Response::json(['error' => 'Could not determine authenticated user_id.'], 500);
				}

				// note: the sdk method signature (per your installed copy) returns a shop resource,
				// even though the endpoint can return a list. we'll handle both shapes
				$shopOrCollection = \Etsy\Resources\Shop::getByUserId($userId);

				// normalize to arrays for json
				$toArray = static function ($resource) {
					// most sdk resources expose ->toArray()
					if (is_object($resource) && method_exists($resource, 'toArray')) {
						return $resource->toArray();
					}
					// fallback: cast public props
					return is_object($resource) ? get_object_vars($resource) : $resource;
				};

				$payload = null;

				// single shop resource?
				if (is_object($shopOrCollection) && get_class($shopOrCollection) === ShopService::class) {
					$payload = [$toArray($shopOrCollection)];
				}

				// some api versions return a collection
				elseif (is_object($shopOrCollection) && method_exists($shopOrCollection, 'toArray')) {
					$payload = $shopOrCollection->toArray();
				}

				// raw array/object fallback
				else {
					$payload = (array)$shopOrCollection;
					// if the array isn’t a pure list, try common keys
					if (!array_is_list($payload)) {
						$payload = $payload['results'] ?? $payload['data'] ?? [$payload];
					}
				}

				// safety: ensure it's a list
				if (!is_array($payload) || (is_array($payload) && !array_is_list($payload))) {
					$payload = [$payload];
				}

				// persist primary shop_id for later use
				$primaryShopId = $payload[0]['shop_id'] ?? 0;
				if ($primaryShopId > 0) {
				  // store without TTL (or pass minutes as 3rd arg if you want an expiry)
				  EtsyAuth::cache()->set('shop_id', $primaryShopId);
				}

				return Response::json([
					'authorized' => true,
					'count'      => count($payload),
					'shops'      => $payload,
				]);

			} catch (\Throwable $e) {
				return Response::json([
					'error' => 'Failed to fetch shops from Etsy: ' . $e->getMessage(),
				], 500);
			}
		}
	],


	/**
	 * get listings from etsy api/cache
	 */
	[
		'pattern' => 'etsy/listings',
		'method'  => 'GET',
		'action'  => function () {
			if (!EtsyAuth::client()) {
				return Response::json([
					'authorized' => false,
					'error'      => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			$force = in_array(strtolower((string)(get('refresh') ?? '')), ['1','true','yes'], true);

			$svc     = new ShopService();
			$payload = $svc->getCombinedListings($force);

			// choose a sensible status on error
			if (!($payload['authorized'] ?? false) && isset($payload['error'])) {
				$code = str_contains(strtolower($payload['error']), 'token') ? 401 : 500;
				return Response::json($payload, $code);
			}

			return Response::json($payload, 200);
		}
	],


	/**
	 * get listing images
	 */
	[
		'pattern' => 'etsy/listings/(:num)/images',
		'method'  => 'GET',
		'action'  => function (int $listingId) {
			if (!EtsyAuth::client()) {
				return Response::json([
					'authorized' => false,
					'error'      => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			$svc       = new ShopService();
			$fromCache = $svc->findListingImagesFromCombined($listingId);

			if (is_array($fromCache)) {
				return Response::json([
					'authorized' => true,
					'listing_id' => $listingId,
					'count'      => count($fromCache),
					'images'     => $fromCache,
				], 200);
			}

			// live fetch (no write; page-level cache stays the single source of truth)
			try {
				$images = $svc->getListingImagesLive($listingId);
				return Response::json([
					'authorized' => true,
					'listing_id' => $listingId,
					'count'      => count($images),
					'images'     => $images,
				], 200);
			} catch (\Throwable $e) {
				return Response::json([
					'error' => 'Failed to fetch listing images: ' . $e->getMessage(),
				], 500);
			}
		}
	],

	/**
	 * debug/utility route
	 * show token status (do not expose publicly)
	 */
	[
		'pattern' => 'etsy/oauth/status',
		'action'  => function () {
			$cache   = EtsyAuth::cache();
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
