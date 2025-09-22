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
				if (is_object($shopOrCollection) && get_class($shopOrCollection) === EtsyShop::class) {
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
	 * get all listings from shop (images included)
	 * caches the combined payload: listings+images:{shop_id}:{hash(params)}
	 */
	[
		'pattern' => 'etsy/listings',
		'method'  => 'GET',
		'action'  => function () {
			if (!EtsyAuth::client()) {
				return Response::json([
					'authorized' => false,
					'error' => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			try {
				// resolve shop_id
				$shopId = get('shop_id') ?? 0;

				if ($shopId <= 0) {
					$cached = Scottboms\EtsySDK\EtsyAuth::cache()->get('shop_id');
					if (is_numeric($cached)) {
						$shopId = $cached;
					}
				}

				if ($shopId <= 0) {
					$me = \Etsy\Resources\User::me();
					$userId = $me->user_id ?? 0;
					if ($userId <= 0) {
						return Response::json(['error' => 'Could not determine authenticated user_id.'], 500);
					}
					$shop = \Etsy\Resources\Shop::getByUserId($userId);
					if (is_object($shop) && property_exists($shop, 'shop_id')) {
						$shopId = $shop->shop_id;
					} elseif (is_array($shop)) {
						$shopId = $shop['shop_id'] ?? 0;
					}
					if ($shopId <= 0) {
						return Response::json(['error' => 'Could not determine shop_id for the user.'], 500);
					}
					Scottboms\EtsySDK\EtsyAuth::cache()->set('shop_id', $shopId);
				}

	      // build sdk params (force includes[]=images)
				$params = [];

				if ($state = trim(get('state') ?? '')) $params['state']  = $state; // active|inactive|draft
				if ($limit = get('limit') ?? 0) $params['limit']  = max(1, min($limit, 100));
				if ($offset = get('offset') ?? 0) $params['offset'] = max(0, $offset);

				if ($includes = trim(get('includes') ?? '')) {
					$params['includes'] = array_map('trim', explode(',', $includes));
				}
				// always include images
				$params['includes'] = array_values(array_unique(array_merge(
					($params['includes'] ?? []),
					['images']
				)));

				if ($sectionIds = trim(get('shop_section_ids') ?? '')) {
					// accept comma-separated list or single int
					$params['shop_section_ids'] = strpos($sectionIds, ',') !== false
						? array_map('intval', array_map('trim', explode(',', $sectionIds)))
						: $sectionIds;
				}

				if ($sortOn = trim(get('sort_on') ?? '')) $params['sort_on'] = $sortOn; // created|price|...
				if ($sortDir = trim(get('sort_order') ?? '')) $params['sort_order'] = $sortDir; // asc|desc

				// combined cache key
				$paramsForKey = $params;
				foreach (['includes', 'shop_section_ids'] as $k) {
					if (isset($paramsForKey[$k]) && is_array($paramsForKey[$k])) {
						$arr = $paramsForKey[$k]; sort($arr); $paramsForKey[$k] = $arr;
					}
				}
				ksort($paramsForKey);
				$combinedKey = 'listings+images:' . $shopId . ':' . substr(sha1(json_encode($paramsForKey)), 0, 16);

				$cache       = Scottboms\EtsySDK\EtsyAuth::cache();
				$ttlCombined = option('scottboms.etsy-sdk.listingsWithImagesTtl') ?? 30;
				$force       = in_array(strtolower(get('refresh') ?? ''), ['1', 'true', 'yes'], true);

				// serve from combined cache
				if (!$force && ($warm = $cache->get($combinedKey))) {
					return Response::json($warm, 200);
				}

				// fetch listings (images included)
				$collection = \Etsy\Resources\Listing::allByShop($shopId, $params);

				// normalize to array
				$listings = [];
				if (is_object($collection) && method_exists($collection, 'toArray')) {
					$listings = $collection->toArray();
				} elseif (is_object($collection) && property_exists($collection, 'data')) {
					$listings = array_map(function ($item) {
						return is_object($item) && method_exists($item, 'toArray') ? $item->toArray() : $item;
					}, $collection->data ?? []);
				} elseif (is_array($collection)) {
					$listings = $collection;
				}

				// normalize nested images to an array of arrays
				if (!empty($listings)) {
					foreach ($listings as &$l) {
						// make sure listing is an array
						$l = is_array($l) ? $l : (is_object($l) && method_exists($l, 'toArray') ? $l->toArray() : $l);

						$imgs = $l['images'] ?? null;

						// case 1: images is a collection-like object with ->toArray()
						if (is_object($imgs) && method_exists($imgs, 'toArray')) {
							$l['images'] = $imgs->toArray();
							continue;
						}

						// case 2: images is an object with ->data holding image resources
						if (is_object($imgs) && property_exists($imgs, 'data')) {
							$l['images'] = array_map(
								fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : $img,
								$imgs->data ?? []
							);
							continue;
						}

						// case 3: images is an assoc array with 'data' or 'results'
						if (is_array($imgs) && (isset($imgs['data']) || isset($imgs['results']))) {
							$inner = $imgs['data'] ?? $imgs['results'] ?? [];
							$l['images'] = array_map(
							fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : $img,
								$inner
							);
							continue;
						}

						// case 4: images is already a list, but may contain objects -> map them
						if (is_array($imgs)) {
							// if it's a pure list, convert any objects inside
							if (array_keys($imgs) === range(0, count($imgs) - 1)) {
								$l['images'] = array_map(
									fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : $img,
									$imgs
								);
							} else {
								// not a pure list; last resort pick common containers
								$inner = $imgs['data'] ?? $imgs['results'] ?? [];
								$l['images'] = array_map(
									fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : $img,
									$inner
								);
							}
							continue;
						}

						// fallback: ensure key exists
						if (!isset($l['images'])) {
							$l['images'] = [];
						}
					}
					unset($l);
				}

				// build and cache payload (contains `images`)
				$payload = [
					'authorized' => true,
					'shop_id'    => $shopId,
					'count'      => count($listings),
					'listings'   => $listings,
				];

				$cache->set($combinedKey, $payload, $ttlCombined);
				return Response::json($payload, 200);

			} catch (\Throwable $e) {
				// serve stale combined on error if available
				if (isset($combinedKey)) {
					$cache = $cache ?? Scottboms\EtsySDK\EtsyAuth::cache();
					if ($stale = $cache->get($combinedKey)) {
						return Response::json($stale, 200);
					}
				}
				return Response::json(['error' => 'Failed to fetch listings: ' . $e->getMessage()], 500);
			}
		}
	],


	/**
	 * get all images for a given listing
	 * tries the page-level combined cache first or fetches live
	 */
	[
		'pattern' => 'etsy/listings/(:num)/images',
		'method'  => 'GET',
		'action'  => function (int $listingId) {
			if (!EtsyAuth::client()) {
				return Response::json([
					'authorized' => false,
					'error' => 'Missing or expired token. Visit /etsy/oauth/start to connect.'
				], 401);
			}

			try {
				// try serving the page-level combined cache (if present)
				$cache  = Scottboms\EtsySDK\EtsyAuth::cache();
				$shopId = $cache->get('shop_id') ?? 0;

				if ($shopId > 0) {
					// use "no-params" variant
					$keyNoParams = 'listings+images:' . $shopId . ':' . substr(sha1(json_encode([])), 0, 16);
					if ($warm = $cache->get($keyNoParams)) {
						foreach ($warm['listings'] ?? [] as $it) {
							$it = is_array($it) ? $it : $it;
							if ($it['listing_id'] ?? 0 === $listingId) {
								$imgs = $it['images'] ?? [];
								return Response::json([
									'authorized' => true,
									'listing_id' => $listingId,
									'count'      => is_countable($imgs) ? count($imgs) : 0,
									'images'     => $imgs,
								], 200);
							}
						}
					}
				}

				// otherwise fetch live
				$coll = \Etsy\Resources\ListingImage::all($listingId);

				if (is_object($coll) && method_exists($coll, 'toArray')) {
					$images = $coll->toArray();
				} elseif (is_object($coll) && property_exists($coll, 'data')) {
					$images = array_map(
						fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : $img,
						$coll->data ?? []
					);
				} elseif (is_array($coll)) {
					$images = $coll;
				} else {
					$images = [];
				}

				return Response::json([
					'authorized' => true,
					'listing_id' => $listingId,
					'count'      => is_countable($images) ? count($images) : 0,
					'images'     => $images,
				], 200);

			} catch (\Throwable $e) {
				return Response::json(['error' => 'Failed to fetch listing images: ' . $e->getMessage()], 500);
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
