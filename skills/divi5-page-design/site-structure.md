# Site structure and menus

Use when adding pages to a menu, building or reviewing the main menu, or building the header and footer. Tools: `list_content`, `list_menus`, `get_menu`, `save_menu`, `restore_menu`, `set_front_page`, and the Theme Builder tools for the header and footer that show the menu.

## Before touching a menu

1. `list_content` (pages, published and draft) and `list_menus` / `get_menu`. Know what exists and which menu sits in which location.
2. Write the proposed structure as an indented list and show it to the user. A menu is visible on every page; never change it without a yes.
3. Only published pages go into a menu. A draft in the menu is a broken link for visitors: say which pages still need publishing and leave them out until they are.

## How to structure the main menu

- **Five to seven top-level items.** More than seven and nobody reads them. Fold the rest under a parent or move it to the footer.
- **Order by what visitors want**, not by the company's org chart: what you do → proof → who you are → contact. Typical local business: Home (or the logo only) · Diensten · Projecten · Over ons · Contact.
- **One level of dropdown at most.** A dropdown under "Diensten" with the service pages is fine; a dropdown inside a dropdown is not.
- **The parent of a dropdown is a real page** (an overview that links to the children), never a dead "#" link. On phones the parent must still be reachable.
- **Labels are one or two plain words** in the visitor's language, the same words as the page's H1 topic: "Badkamer tegelen", not "Onze oplossingen". No "Welkom", no "Meer".
- **Contact is last and may be a button** (the header's call-to-action), with the phone number beside it for a local business.
- **Service pages**: up to about seven in the dropdown, most requested first. With more, group them or link only the overview.
- **Do not duplicate**: an item appears once. The logo links home, so a "Home" item is optional; keep it only when the user wants it.
- **Legal pages** (privacy, terms, cookies) belong in the footer menu, not the main menu.

## Footer

A footer menu repeats the main destinations in plain links, adds the legal pages, and sits beside the business name, address, phone, opening hours and service area (the same facts as the business profile; local search needs them identical everywhere).

## URLs follow the structure

- Child pages get a parent page when the site already works that way (`/diensten/badkamer-tegelen/`). Follow the existing pattern; do not mix both styles.
- Never change the slug or parent of a published page without the user's explicit yes: the old address stops working.
- Every page in the menu is reachable in at most two clicks from the home page, and every service page links back to the overview and to contact.

## Multilingual sites

With TranslatePress the menu is translated string by string, not duplicated. Keep one menu; translate its labels with the translation tools after the pages are published.

## After saving

`get_menu` to confirm what was stored, open the site at 1440px and 390px, open the dropdown and the phone menu, click every item. Undo with `restore_menu`.
