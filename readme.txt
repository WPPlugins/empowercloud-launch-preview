=== Empowercloud Launch Preview ===
Contributors: empowercloud
Tags: preview, redesign, staging, menus, launch
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Preview a redesign on your live site: new menu, new home page and draft pages at their real addresses. Visitors see nothing until you go live.

== Description ==

Redesigning a site usually means a staging copy, or publishing and hoping. Empowercloud Launch Preview lets you build the new version right on your live site and see it whole before anyone else does.

* **New menus** - classic themes: pick a different menu for any menu location. Block themes: pick a different navigation menu to show in place of the live one.
* **New home page** - pick a draft page as the home page.
* **Draft pages at their real addresses** - a draft can take over the address of a live page, or appear at its own new address. Links in the menu go to the right place.
* **Only for the people you choose** - administrators only, or editors too. They must be signed in. Visitors keep seeing the live site.
* **Switch on and off from the toolbar** - a red bar reminds you when preview is on.
* **Go live in one step** - publish every page, swap the menus and the home page at once. Replaced pages are kept as private pages, never deleted.
* **Undo** - put the old pages, addresses, menus and home page back with one click.

Nothing is copied, nothing is sent anywhere, and there is no account to create.

= How to use it =

1. Make your new pages as drafts. Make your new menu as a separate menu: under Appearance > Menus (classic themes, do not assign it to a location) or in the Site Editor under Navigation (block themes).
2. Go to Appearance > Empowercloud Launch Preview. Pick the new menu, the new home page and tick the draft pages. For each page, choose whether it replaces a live page or is a new page.
3. Click "Open the preview". Click around the whole site. Use the toolbar or the red bar to switch back to the live site.
4. When you are happy, tick the box and click "Go live now".
5. If something is wrong, tick the box under "Undo the last go-live" and click "Undo go-live".

== Frequently Asked Questions ==

= Can visitors see my drafts? =

No. Preview only works for signed-in users you allow, and only after they switch it on. Pages are sent with no-cache headers while preview is on.

= Does it work with page caching? =

Most caching plugins and hosts do not cache pages for signed-in users, so preview works. If yours caches signed-in users, exclude requests with the empowercloud_launch_preview cookie.

= Does it work with page builders? =

Preview shows draft pages through WordPress's normal page display, so page builders that save their layout with the page are expected to work. It has been tested with the block editor, a classic theme (Twenty Twenty-One) and a block theme (Twenty Twenty-Five).

= What does going live change? =

Only what is listed on the screen before you click: the chosen pages are published, replaced pages become private with "-old-" and the date added to their address, menu links that pointed to a replaced page now point to the new one, and the chosen menus and home page are set. For block themes, the new navigation menu's links are copied into the live navigation menu, so every template that shows it updates.

= What does undo put back? =

Every page's address, status, title, parent and date, the menu links, the menu locations, block-theme navigation menus and the home page setting, exactly as they were just before the last go-live. Page content you edited after going live is kept; changes made to navigation menus after going live are replaced by the old menu.

= Does it change theme settings like a header button? =

No. Theme options outside menus and the home page are not touched.

= Multisite? =

Yes. Each site has its own preview.

== Screenshots ==

1. The Empowercloud Launch Preview settings screen.
2. A site in preview, with the red reminder bar.

== Changelog ==

= 1.0.0 =
* First release.
