# Tijaraq for WooCommerce

Connects your WooCommerce store to [Tijaraq](https://tijaraq.com): products, stock, orders and couriers in one place.

## Download

**[Download tijaraq.zip](https://github.com/foridpathan/tijaraq-wp-plugin/releases/latest/download/tijaraq.zip)** (always the newest version)

Use this link, not the green **Code → Download ZIP** button. That one holds the source code, and WordPress would install it as a second plugin instead of updating the first.

## Install

1. In WordPress, open **Plugins → Add New → Upload Plugin** and choose `tijaraq.zip`.
2. Choose **Install Now**, then **Activate**.
3. In Tijaraq, open **Channels**, choose **WooCommerce** and enter the address of your store.
4. Your store opens and asks you to confirm. Choose **Authorize connection**.

To update, upload the new zip the same way and choose **Replace current with uploaded**. Your connection stays.

## Requirements

- WordPress 6.4 or newer
- WooCommerce 8.2 or newer
- PHP 7.4 or newer
- A store address that starts with `https://`

## What is sent to Tijaraq

Nothing is sent until you authorize the connection. After that, the plugin sends product, stock and order data to `app.tijaraq.com`, including the customer's name, contact details and addresses. The full list is under "External services" in [readme.txt](readme.txt).

[Privacy policy](https://app.tijaraq.com/privacy-policy) · [Terms of service](https://app.tijaraq.com/terms-of-service)

## For developers

```sh
composer install
composer test
sh bin/build.sh            # builds tijaraq.zip
```

To release: change the version in both places in `tijaraq.php` and the `Stable tag` in `readme.txt`, add a changelog entry, commit, then push a tag with the same number, such as `v0.4.0`. GitHub tests the plugin and publishes the zip.

`readme.txt` is the page shown on WordPress.org. This file is the one shown on GitHub.

## License

MIT
