# Funnel Extras for CartFlows

An add-on for the **free** [CartFlows](https://wordpress.org/plugins/cartflows/) plugin. It adds:

| Feature | Where you find it |
|---|---|
| **Order bumps** (several per checkout, with discount) | Funnel → Checkout step → *Order Bumps* |
| **Upsell / downsell offers** with one-click accept | Funnel → Offer step |
| **Product options** on checkout (all / pick one / pick several) | Checkout step → *Products* → *Product Options* |
| **Quantity + / − buttons** for the buyer (on/off per checkout) | *Product Options* → *Allow Quantity Change* |
| **Custom checkout fields**, including *Multiple Checkbox* | Checkout step → *Checkout Form* → *Field Editor* |
| **Funnel analytics**: visits, orders, revenue, bump and offer revenue, per-step stats | CartFlows → *Dashboard* and *Analytics* |

CartFlows itself is **not replaced or edited**. It stays the official copy from WordPress.org, so it keeps
auto-updating. This add-on hooks into it and, where CartFlows has no hook, patches its admin screens in
memory (see [How it works](#how-it-works)).

> This is an independent project. It is not made, endorsed or supported by CartFlows or Brainstorm Force.
> It contains no CartFlows Pro code. If you have CartFlows Pro with an active license, Pro handles these
> screens and the add-on's admin patches turn themselves off.

---

## Requirements

- WordPress 6.0+ and PHP 7.4+
- WooCommerce
- CartFlows (free) **3.2.0 or newer**. Tested with 3.2.0, 3.2.1, 3.3.0, 3.3.4 and 3.4.0.
- The CartFlows **new admin UI** (the default). The legacy admin UI is not patched.
- `wp-content/uploads` must be writable (patched admin scripts are cached there).

## Install

1. Install and activate **WooCommerce** and **CartFlows** from *Plugins → Add New*.
2. Download this add-on: open https://github.com/jobayerbd/funnel-extras-for-cartflows, click **Code → Download ZIP**.
3. *Plugins → Add New → Upload Plugin*, choose the ZIP, **Install Now**, then **Activate**.
   - If WordPress names the folder `funnel-extras-for-cartflows-main`, that is fine.
4. Open **CartFlows → Funnels** once. The add-on builds its patched admin screens on that first visit.
5. Check **Tools → Funnel Extras**. Every row should show all patches applied and nothing skipped.

## Moving from a customized ("modded") CartFlows build

If your site runs a CartFlows copy that was edited to include these features (for example a plugin named
*"CartFlows (Customized by …)"*), switch to official CartFlows + this add-on. **Funnels, steps, settings,
order bumps, offers, product options and orders are stored in the database, so nothing is lost.**

1. Take a backup (files and database).
2. Install and activate this add-on first. While the customized build is active, the add-on stays off and
   shows a notice. That is expected.
3. *Plugins* → deactivate the customized CartFlows, then **Delete** it. Deleting a plugin removes its files only;
   CartFlows keeps its data unless *"Delete plugin data on plugin deletion"* is on in CartFlows → Settings,
   so check that this option is **off** before deleting.
4. *Plugins → Add New* → search **CartFlows** → install and activate the official plugin.
5. Visit **CartFlows → Funnels**, then **Tools → Funnel Extras** to confirm the patches applied.
6. Clear your page cache (LiteSpeed, WP Rocket, Cloudflare and so on), open a checkout page and place a test order.

## Updating

- **CartFlows** updates normally from *Dashboard → Updates*, or automatically. After an update the add-on
  notices the changed files and rebuilds its patched admin screens on the next admin visit.
- **This add-on**: download the new ZIP and upload it (WordPress asks to replace the current version).

## After a CartFlows update: what can break, and what to do

The front-end features (order bumps, offers, product options, quantity buttons, custom fields, visit tracking)
use CartFlows and WooCommerce hooks. These rarely change.

The admin screens are patched by matching small, stable pieces of CartFlows' compiled JavaScript.
If CartFlows rewrites one of those pieces:

- that one patch is **skipped**, never half-applied, so CartFlows' screen still works as it does without the
  add-on (for example a section shows CartFlows' own "Upgrade" panel again);
- a yellow notice appears in wp-admin, and **Tools → Funnel Extras** lists which patch was skipped;
- the settings already saved keep working on the checkout pages.

What you can do then:

1. Press **Rebuild** on *Tools → Funnel Extras* (rarely needed; it rebuilds after every CartFlows update anyway).
2. Update this add-on if a newer version exists.
3. Or roll CartFlows back to the last version listed under *Requirements* (WP Rollback plugin, or download an
   older ZIP from the *Advanced View* page of CartFlows on WordPress.org).
4. Open an issue on GitHub with the CartFlows version and the list from *Tools → Funnel Extras*.

## Options

**Tools → Funnel Extras** shows the versions and patch report, and has one option:

- *Show a notice instead of the pricing page when someone clicks an "Upgrade to Pro" button.*
  Off by default. Useful on client sites so the client is not sent to a pricing page for features the site
  already has. The notice text can be changed.

## How it works

```
funnel-extras-for-cartflows/
├── funnel-extras-for-cartflows.php     plugin header, constants
├── includes/
│   ├── class-fefc-plugin.php           loads modules on `cartflows_init`, notices, Tools page
│   ├── class-fefc-core-patches.php     PHP changes made through CartFlows / WP hooks
│   └── class-fefc-bundle-patcher.php   runtime patcher for CartFlows' admin JavaScript
├── modules/                            the features (order bump, offer, product options, ...)
├── patches/
│   ├── editor-app.json                 patches for the funnel / step editor
│   └── settings-app.json               patches for dashboard, analytics, funnel list
└── tools/                              developer tools (not loaded by WordPress)
```

**PHP side.** The modules load on CartFlows' `cartflows_init` action. Missing settings are added through
CartFlows filters such as `cartflows_checkout_meta_options`, `cartflows_admin_checkout_meta_fields`,
`cartflows_admin_checkout_step_data` and `cartflows_admin_save_meta_field_values`. One request has no filter
(the dashboard stats AJAX call); the add-on buffers its JSON answer and adds its numbers before it is sent.

**Admin JavaScript.** CartFlows' admin screens are compiled React bundles
(`admin-core/assets/build/editor-app.js` and `settings-app.js`). When WordPress prints one of them, the add-on:

1. reads the stock file from the CartFlows folder;
2. applies each patch in `patches/*.json`: a regular expression anchored on stable text such as strings,
   option names and CSS classes. Minified variable names are captured, never hard-coded. A patch is used
   only if it matches **exactly once**;
3. saves the result as `wp-content/uploads/fefc-cache/<bundle>-<hash>.js`. The hash covers the CartFlows
   file, the patch file and the add-on version, so any update produces a fresh build;
4. serves that file instead of the original. Images still load from the CartFlows folder.

Nothing in the CartFlows folder is ever written to. Deactivating the add-on deletes the cache and CartFlows
is exactly stock again.

## Known limitations

- The **legacy** CartFlows admin UI is not patched. Use the new UI (the default).
- When you **import a ready-made funnel template** that contains upsell/downsell steps, free CartFlows skips
  those steps. Add offer steps to the funnel by hand after the import.
- Page builders: offer and checkout pages built with Elementor, Gutenberg or shortcodes work. Other builders
  have not been tested.

## Uninstall

Deactivate and delete the add-on. Its patched-script cache is removed. Data saved in funnel steps (order bumps,
product options, offers) and the visits table `{prefix}cartflows_funnel_visits` stay in the database, so
re-installing brings everything back.

## For developers

Check that the patches still apply to a CartFlows release, without WordPress:

```bash
# unzip the CartFlows release somewhere, then:
php tools/test-patches.php /path/to/cartflows build-out
node --check build-out/editor-app.js
node --check build-out/settings-app.js
# no new undefined variables compared with the stock bundles (needs `npm i eslint globals`):
node tools/check-undefined.js /path/to/cartflows/admin-core/assets/build/settings-app.js build-out/settings-app.js
node tools/check-undefined.js /path/to/cartflows/admin-core/assets/build/editor-app.js  build-out/editor-app.js
```

`tools/genpatch.js` and `tools/patch-config.js` regenerate `patches/*.json` from a diff between a stock bundle
and a reference bundle that has the wanted UI. `tools/hunks.js` produces that diff.

---

## বাংলায় সংক্ষেপে (Banglish quick guide)

- **Ki eta?** Free CartFlows er upor ekta add-on. Order bump, upsell/downsell offer, product options
  (quantity + / − shoho), custom checkout field ar analytics dey. CartFlows plugin ta bodlay na, tai CartFlows
  nijer moto auto-update hote parbe.
- **Install:** WooCommerce + official CartFlows install korun → ei repo er ZIP (*Code → Download ZIP*) upload
  kore activate korun → ekbar *CartFlows → Funnels* khulun → *Tools → Funnel Extras* e dekhun shob patch
  "applied" ache kina.
- **Customized CartFlows theke shift:** backup nin → add-on install korun → customized CartFlows deactivate
  kore delete korun (CartFlows → Settings e *Delete plugin data on plugin deletion* off ache kina age dekhe nin) → official CartFlows
  install korun. Funnel, order bump, offer, setting shob database e thake, kichu harabe na.
- **CartFlows update er por:** kono patch na mille sheta skip hoy, site bhange na. wp-admin e holud notice ashbe,
  *Tools → Funnel Extras* e kon patch skip hoyeche dekha jabe. Tokhon add-on update korun, ba CartFlows ager
  version e rollback korun.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
