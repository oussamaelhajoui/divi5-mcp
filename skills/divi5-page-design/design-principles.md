# Design principles

Distilled for Divi pages from four design skills: taste-skill (Leonxlnx), impeccable (pbakaus), emil-design-eng (Emil Kowalski) and awwwards-inspiration (INSANE0777). Their judgment and process are kept; their code is translated to what Divi 5 offers natively (fonts by name, flex and grid, shadows, dividers, animation, scroll effects, transforms, hover transitions) plus page CSS for the rest. Do not load those skills on top of this file: they tell you to run scripts, install tools and use JavaScript motion libraries, none of which apply here.

The bar: a page that would not look out of place in a design gallery. Plain and correct is not enough.

The site's design system and authoring guide win over anything here.

## Before designing

1. **One-line read.** Write: what kind of business, who must act on this page, and what should they do. A local service business leads with photographs of real work; effects and decoration stay out.
2. **References (when the request is open, e.g. "make it premium").** Open 2–3 strong sites in the same trade or mood. Look at the whole page, not the hero thumbnail. Note section order, band backgrounds, type mood and what proof they show. State your direction in two sentences, each choice traceable to a reference. Never copy a layout or text.
3. **Concept test.** Could this page belong to any other business in any other town? If yes, it is generic: add the trade, the place, real work and real facts.
4. **Copy first.** Write every heading, paragraph and button label before building. Layout follows content.

## Copy

- H1: 2–8 words, at most 3 lines, names the trade plus the place or the buyer. No question or riddle headlines.
- One hard fact on the first screen (years, area served, guarantee, response time). Only real facts; mark anything you assumed and ask.
- Sub-line under the H1: 15–30 words. Section headings contain a noun and stay under about 8 words. Supporting paragraphs about 25 words; body lines 60–75 characters wide.
- Buttons: verb plus object, 1–5 words ("Vraag een offerte aan"). Never "Learn more", "Discover", "Explore". One wording per intent across the site. At most two actions in the hero, one primary button per section.
- Never invent reviews, statistics, names, awards or client logos. No "500+ projects" strips unless the owner gave the number.
- Cut filler and self-praise: seamless, elevate, unlock, robust, bespoke, craftsmanship, transform your space, passion, and words like honest, calm or simply said about oneself. Read each string aloud; if no real tradesperson would say it, rewrite it.
- Keep phone number, address, service area and opening hours visible. Local customers and local search both need them.
- An eyebrow line above a heading at most once per three sections; no numbered section labels.

## Composition

- Lock four things for the whole page: one accent colour, one corner-radius scale, one card style, one button pair (primary and secondary).
- Vary sections. Across a page use at least four different layouts (full-width photo band, text plus image, cards, list with detail, quote, call-to-action). No more than two image-and-text splits in a row. Do not make three identical icon cards the backbone of the page.
- Cards only when the grouping means something. Shadows soft and tinted toward the background, never heavy black.
- Hero: eyebrow or none, headline, sub-line, actions. Nothing else. Top padding at most about 96px on desktop so the headline sits in the first screen.
- More space above a heading than below it. Use the spacing scale from the design system; same gap for same relationship everywhere.
- Colour is spent on purpose: mostly neutral bands, the accent for actions and one or two highlights. No gradient text. Text at least 4.5:1 against its background, large headings at least 3:1.
- Headings step clearly: roughly 36–60px for H1 and H2 on desktop, no oversized shouting H1; always give tablet and phone sizes.
- Photographs of the actual work, people and place beat stock. A stock photo must match the trade exactly. No decorative gradients standing in for images.

## A signature

Every page gets one thing a visitor remembers: an oversized typographic headline, a photograph that breaks out of its column, an overlapping card, a strong diagonal or divider, a bold colour band. One, executed well. Everything else stays quiet so it reads.

- Type carries the design: pick fonts with character (a distinctive display face for headings, a calm text face for body), set headings tight and large, body generous. Fluid sizes with `clamp()` through the design system or page CSS.
- Asymmetry over centred stacks: offset columns, uneven splits (7/5, 8/4), text that aligns to one edge.
- Whitespace is a material: generous around the signature element, tighter inside groups.
- Photographs large and uncropped where they are good; never a row of small equal thumbnails as the main visual.

## Image treatment

A photograph dropped in as a plain rectangle looks unfinished. Decide the treatment once and keep it consistent across the page.

- **Corner radius**: give content images the radius from the design system. On the image module the border and box shadow belong to the `image` element, not the module: `image.decoration.border.desktop.value.radius` with `{"sync":"on","topLeft":"16px","topRight":"16px","bottomRight":"16px","bottomLeft":"16px"}` (shape taken from Divi's source and from real column borders; confirm with `get_attribute_reference` and in the preview). Same radius as cards and buttons, or deliberately none everywhere. Never a mix.
- **Shape as signature**: at most one or two images per page get a distinctive shape: one large asymmetric radius (for example one corner at 120px, the others small), an arch, a circle for portraits, or a slanted edge. Use it on the image that matters most.
- **How**: radius through attributes. Other shapes with page CSS on that image's class: `clip-path: inset(0 round 0 0 160px 0)`, `ellipse()`, `circle()`, `polygon()`, or `mask-image` with a gradient for a soft fade. Shapes built from CSS functions need no external file. Give the module a CSS class through its attributes group and target that class.
- **Divi's own background masks and patterns** exist for section backgrounds; look their shape up before use and keep them subtle.
- **Framing**: an offset coloured block or outline behind a photo, a thin border, or a soft tinted shadow adds depth; pick one device per page.
- **Crop and ratio**: set a consistent aspect ratio for images in a row (`aspect-ratio` plus `object-fit: cover` in page CSS when attributes cannot), so a grid never has ragged heights.
- Check every shaped image at phone width: a shape that works at 600px wide can cut off a face at 300px.

## Motion and hover

Look up the exact attribute shape first (`get_attribute_reference`, then Divi's source). Verify every effect in the browser.

- Ask first: why does this move? If there is no reason, it does not move.
- Hover: small and quick. Lift a card about 2px, zoom a photo 1.02–1.03, shift a button's colour. 150–250ms, ease-out. Never animate everything at once.
- Entrance: one moment per page (the hero headline or the signature element), short, from 0.95 scale or a small offset plus opacity; never from scale 0; stagger groups by 30–80ms.
- Scroll effects and sticky elements only where they explain something (a sticky heading beside a long list, a slow parallax on one photograph).
- Nothing that delays reading the content; the page must be complete and readable with motion reduced.

## Critique rubric

Score each line 0–4 from the screenshots at 1440px and 390px. Below 3 is a defect.

| Line | What 4 looks like |
|---|---|
| Hierarchy | Squint: the headline, the main action and the section breaks are still obvious. |
| Readability | Every text passes contrast; nothing invisible; line length comfortable. |
| Specificity | Passes the concept test: this trade, this place, real work, real facts. |
| Rhythm | Consistent spacing; bands alternate with intent; no accidental gaps. |
| Consistency | One accent, one radius, one card style, one button pair; headings step evenly. |
| Mobile | Stacks in a sensible order; text and tap targets comfortable; no sideways scroll. |
| Copy | No filler, no invented proof; buttons say what happens. |

Report defects as a table: **Before | After | Why**, most severe first (P0 blocks use, P1 hurts trust, P2 polish). Fix all defects of a round in one batch, then look again.
