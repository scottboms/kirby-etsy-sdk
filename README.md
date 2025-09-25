# Etsy Shop Display for Kirby

Integrates with the Etsy API to add a simple display-only integration with an Etsy shop. Requires an Etsy account and Developer API key.

## Installation

### [Kirby CLI](https://github.com/getkirby/cli)
    
```bash
kirby plugin:install scottboms/kirby-etsy-sdk
```

### Git submodule

```bash
git submodule add https://github.com/scottboms/kirby-etsy-sdk.git site/plugins/etsy-sdk
```

### Copy and Paste

1. [Download](https://github.com/scottboms/kirby-etsy-sdk/archive/master.zip) the contents of this repository as Zip file.
2. Rename the extracted folder to `etsy-sdk` and copy it into the `site/plugins/` directory in your Kirby project.


## Usage

To access the [Etsy API](https://developers.etsy.com/documentation), you will first need to [create an App ](https://www.etsy.com/developers/register) to retrieve an API key, secret, and set a callback URL. Those values can then be added to your site config which will allow access from the Panel and also to your templates.

**Required:**

These private properties should be stored securely outside version control systems. This can be done by creating an `env.php` file in the site/config folder and adding that to your `.gitignore` rules.

| Property     | Default  | Req? | Description                                                     |
|--------------|----------|------|-----------------------------------------------------------------|
| clientId     | `null`   | Yes  | API Key value from Etsy dev site for your app                   |
| clientSecret | `null`   | No   | App secret from Etsy dev site                                   |
| redirectUri  | `null`   | Yes  | Callback url must match value entered in Etsy dev site          |
| scopes       | `null`   | No   | Array of API scopes e.g. ['listings_r','profile_r','shops_r']   |
| cacheKey     | `tokens` | No   | Key name for tokens                                             |
| productsTtl  | `600`    | No   | Time to cache products, default 600s (10 min)                   |

```php
return [
	'cache' => [
		'plugins' => true,
		'scottboms.etsy-sdk' => [
			'type' => 'file'
		]
	],

	'scottboms.etsy-sdk' => [
		'clientId'     => 'API_KEY',
		'clientSecret' => 'SECRET_KEY',
		'redirectUri'  => 'https://SITE.com/etsy/oauth/callback',
		'scopes'       => ['listings_r', 'profile_r', 'shops_r'],
		'cacheKey'     => 'tokens',
		'productsTtl'  => 600,
	],
]
```


To get started, once you've configured the plugin, to generate the necessary access token which will be automatically refreshed as needed, go to `https://site.com/etsy/oauth/start`. Sign in to your Etsy account and you will be redirected back to the Panel on successful saving of the token.

To pre-cache listings from the site, then go to `https://site.com/etsy/oauth/products`. From there you can visit, `https://site.com/shop` to view the shop homepage.


## Compatibility

* Kirby 4.x
* Kirby 5.x

## Disclaimer

This plugin is provided "as is" with no guarantee. Use it at your own risk and always test before using it in a production environment. If you identify an issue, typo, etc, please [create a new issue](/issues/new) so I can investigate.

## License

[MIT](https://opensource.org/licenses/MIT)
