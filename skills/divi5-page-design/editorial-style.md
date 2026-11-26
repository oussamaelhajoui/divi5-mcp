# Editorial house style

The default look when the user gives no other direction. Distilled from studying a Dutch agency designer's web portfolio (clinic, real estate, pharma, ICT, food delivery, industrial sites) as reference. Never copy a specific layout, illustration, logo or text from it; apply the principles. The site's design system and [design-principles.md](design-principles.md) still win; this file sets the defaults inside them.

What makes it work: quiet, small, well-spaced text; light headings; a content column that is narrower than and indented from the navigation; one confident image move per section (full-bleed, overlapping, breaking out of its panel); colour spent almost only on one accent.

## 1. Spacing system

Reference viewport 1440px. Divi breakpoints: desktop above 980px, tablet 768–980px, phone below 768px.

| Token | Fluid | Desktop | Tablet | Phone |
|---|---|---|---|---|
| Container (nav, logo, full-bleed panels) | `min(1280px, 100% - 2 * gutter)` | 1280 | 100% − 2×40 | 100% − 2×20 |
| Page gutter | `clamp(20px, 5.5vw, 80px)` | 80 | 40 | 20 |
| Content indent from logo edge | `clamp(0px, 9.5vw, 140px)` | 140 | 72 | 0 |
| Content width (grids, cards) | `min(1000px, 100%)` | 1000 (≈ 70% vw) | 100% | 100% |
| Text column (heading + intro) | `min(600px, 100%)` | 560–600 (≈ 40% vw) | 560 | 100% |
| Section padding (top / bottom) | `clamp(64px, 9vw, 144px)` | 128 / 144 | 96 / 104 | 64 / 72 |
| Hero-to-first-section gap | | 96 | 72 | 56 |

Rules:

- Logo and nav sit on the container edge. Headings, text and grids start one indent further in, left-aligned. That offset is the most important part of the look; never centre the content column.
- Bottom padding slightly larger than top; a section that ends in an overlapping element adds the overlap to the next section's top padding.
- Text never runs the full content width: intros stop at about 600px (60–75 characters).

**Gap ladder** (same relationship, same gap, everywhere):

| Step | Desktop | Tablet | Phone |
|---|---|---|---|
| eyebrow → short rule | 12 | 10 | 8 |
| rule → heading | 24 | 20 | 16 |
| heading → intro | 24 | 20 | 16 |
| intro → content (grid, list, tabs) | 64 | 48 | 40 |
| content → button row | 48 | 40 | 32 |
| icon → label inside an item | 16 | 16 | 12 |

**Grids and cards**: gutter 40px desktop (row gap 48px), 32px tablet, 24px phone. Icon grids two columns of about 240px each next to a separate element, never four squeezed across. Card padding 32px desktop / 28 tablet / 24 phone; compact list cards (accordion items, tabs) 20–24px. Phone gutter 20px.

Design-system spacing scale: `4, 8, 12, 16, 24, 32, 48, 64, 96, 128, 144`.

## 2. Type

- **Scale**: body 15px desktop (14 phone), line-height 1.75–1.85. Section heading (H2) 36–40px desktop, 30 tablet, 26 phone: about 2.5× body. H1 in a text hero 44–52px. Display title on a photo hero 72–96px (`clamp(44px, 6.5vw, 96px)`), line-height 1.0. Small labels 12–13px.
- **Weights**: section headings light (300) or regular (400), never bold, set in a deep ink colour; the intro under a heading is the bold element (600–700, same size as body or 1px larger). Display titles on photos may be bold (700–800) because they sit on an image.
- **Eyebrows and nav**: 11–12px, uppercase, letter-spacing 0.25–0.35em for eyebrows, 0.12–0.16em for nav, weight 500–600.
- **Tracking**: headings −0.01em; body 0.
- **Line length**: 60–75 characters; card text 35–50.
- **Google Font pairs** (pick one, agree it in the design system):
  - Mulish 300 headings / Mulish 400 body / 700 intro. Calm, clinical, the safest default.
  - Manrope 700 display + Mulish body. Architectural; for property, construction, trades.
  - Barlow 500 headings + Barlow 400 body. Industrial, technical, B2B.
  - Zilla Slab 300 headings + Mulish body. Personal, services, consultancy.
  - Nunito Sans 300 headings + Nunito Sans body. Friendly, consumer.

## 3. Colour

- **Base**: white `#FFFFFF` and a cool near-white `#F5F6F8` alternate as band backgrounds; a deep desaturated band (`#1F2A44` navy, `#24302B` forest or `#2B3138` charcoal) at most once or twice per page.
- **Text**: ink `#1F2A44`-like for headings (never pure black), muted `#5D6676` for body, `#8A93A3` for meta and breadcrumbs. Hairlines `#E3E6EB` on light, `rgba(255,255,255,0.18)` on dark.
- **One accent**, used on: the primary button, the active tab or nav dot, link text in a quick-link row, a small tab on a floating card, the rule under an eyebrow. Nowhere else. Icons stay ink or accent, line only.
- Shadows are tinted with the ink colour, never black.
- Category colours (one per sector or service) only when the categories are real navigation; keep them muted and the same lightness.

## 4. Recurring patterns

Every pattern: content first, attributes first, page CSS only for what attributes cannot do. Give the module a `d5-` class through its attributes and put the snippet in page CSS (`set_page_css`). Look up attribute shapes with `get_attribute_reference`; check every pattern at 1440 and 390.

**4.1 Full-bleed photo hero with oversized title.** When: one strong real photo (project, building, finished work). Anatomy: photo fills the viewport width, 80–90vh; small uppercase nav top; huge title bottom-left on the content indent, about 96px above the photo's bottom edge; optional sub-line at body size. Build: section background image (cover, centre) plus a gradient overlay darkening only the bottom third; one row, column aligned to the bottom (flex, justify end); section min-height through attributes; title as H1 with the display size.

**4.2 Outlined display text.** When: neighbouring items (other projects, other services) shown beside the main title, running off the edge. Never for the H1 itself or for body content. Build: text module with spans inside the heading.

```css
.d5-strip { white-space: nowrap; overflow: hidden; }
.d5-outline { color: transparent; -webkit-text-stroke: 1.5px rgba(255, 255, 255, 0.55); margin-left: 0.6em; }
@media (max-width: 767px) { .d5-outline { display: none; } }
```

**4.3 Card or photo overlapping a section boundary.** When: a quote, key fact or form needs to bridge the hero and the next section. Anatomy: card in the deep band colour or white, radius 12–16px, overlaps the boundary by 48–80px, starts on the content indent. Build: attributes only where possible: negative bottom margin on the module (or row), position relative with z-index 2; next section's top padding increased by the overlap. Shadow from 4.13.

**4.4 Cut-out photo breaking out of a panel.** When: a product, tool or person photographed on transparent background. Anatomy: pale panel (`#F1F3F6`) covering about 70% of the column's height; the image extends 40–60px below (or above) it. Build: image module (transparent PNG or WebP) in a column with this class:

```css
.d5-breakout { position: relative; isolation: isolate; }
.d5-breakout::before { content: ""; position: absolute; z-index: -1; left: 14%; right: 0; top: 0; bottom: 16%; background: #F1F3F6; border-radius: 4px; }
```

**4.5 Eyebrow + rule + heading + narrow intro.** The default section opener. Eyebrow 11px uppercase tracked; a 24×1px rule in the accent 12px below; heading 24px below that; bold intro 24px below, max 600px. Use an eyebrow at most once per three sections (design-principles.md). Build: text module for the eyebrow with this class, heading module, text module with max-width through attributes.

```css
.d5-eyebrow { font-size: 11px; letter-spacing: 0.3em; text-transform: uppercase; }
.d5-eyebrow::after { content: ""; display: block; width: 24px; height: 1px; margin-top: 12px; background: currentColor; }
```

**4.6 Icon grid with thin-line icons.** When: four short, concrete facts or steps. Anatomy: 2×2 grid, each item a 48px rounded square (radius 10px, 1px hairline border) holding a 24px line icon (stroke 1.5), 16px gap, then 2–3 lines of 13–14px text with a bold lead word. On phone: one column, icon inline left of text, no box. Build: blurb modules (icon, border and radius through attributes), two columns per row.

**4.7 Numbered steps with large pale numerals.** When: a process (intake, quote, work, aftercare). Anatomy: numeral 64–88px, weight 300, very pale (`#E4E7EC`), in a fixed 96px column; step title 15px bold; text 14px. 48px between steps. Build: one row per step, columns 1/6 + 5/6 (or a nested row), numeral as a text module with this class. A list version for short items: `01 | label` in 13px, the number muted, a hairline under the column heading.

```css
.d5-num { font-size: clamp(48px, 5.5vw, 88px); font-weight: 300; line-height: 1; color: #E4E7EC; font-variant-numeric: tabular-nums; }
```

**4.8 Hairline-divided columns.** When: three categories, each with a label and a short numbered list. Anatomy: optional line drawing above, label 14px bold, a 1px hairline full column width, list below at 13px with 10px between items. Build: three columns; the hairline as a divider module or a column top border through attributes.

**4.9 Tabs and accordion on cards.** When: product lines, service variants, FAQs. Anatomy: tab bar as separate white cards with a 1px hairline, active tab filled in the dark band colour with white text and a small pointer under it; accordion items as white cards 12px apart on a faded photo or pale band, 20–24px padding, a small round label badge and chevron. Build: tabs and accordion modules styled through their attributes (background, border, radius, padding, active colours). Only the pointer needs CSS; confirm the active class in the preview before relying on it.

```css
.d5-tabs .et_pb_tab_active { position: relative; }
.d5-tabs .et_pb_tab_active::after { content: ""; position: absolute; left: 50%; bottom: -8px; width: 16px; height: 8px; transform: translateX(-50%); background: inherit; clip-path: polygon(0 0, 100% 0, 50% 100%); }
```

**4.10 Coloured tag and arrow labels.** When: sectors, service types or categories that are links. Anatomy: 48–56px tall label with a small line icon, 12px uppercase text, the right end cut into an arrow point. Build: button or text module with link; background from the category colour through attributes.

```css
.d5-arrowtag { clip-path: polygon(0 0, calc(100% - 16px) 0, 100% 50%, calc(100% - 16px) 100%, 0 100%); padding-right: 32px; }
```

**4.11 Round outlined arrow button.** When: secondary links on cards and list items ("read more" without the words). 36–44px circle, 1.5px border in accent or ink, a small arrow centred, fills on hover (200ms). Text links next to it get the same arrow. Build: button module with fixed width and height, radius 999px, border and icon through attributes; or an icon module with circular border.

```css
.d5-roundarrow { width: 44px; height: 44px; border-radius: 999px; display: inline-grid; place-items: center; transition: background-color 0.2s ease-out, color 0.2s ease-out; }
```

**4.12 Organic photo frame.** When: one portrait (owner, team member) or a play button for a video, overlapping a band edge. Use the calm blob recipes from [shapes.md](shapes.md) (`d5-blob-soft`), at most once per page; the play button may share the shape.

**4.13 Soft floating card.** When: a single call to action next to content (online check, quote request). White, radius 12px, padding 32px, optional 6px accent tab on the left edge, shadow wide and faint:

```css
.d5-float { position: relative; box-shadow: 0 30px 60px -24px rgba(31, 42, 68, 0.22), 0 2px 6px rgba(31, 42, 68, 0.04); }
.d5-float::before { content: ""; position: absolute; left: -6px; top: 50%; width: 12px; height: 44px; transform: translateY(-50%); border-radius: 0 8px 8px 0; background: var(--d5-accent, #F28C28); }
```

**4.14 Gradient blob behind cut-out imagery.** When: consumer brands with product or food photography on transparent backgrounds, and a brand that already owns a gradient. The blob bleeds off the top or right edge; images sit on and beyond it. Only behind real cut-outs, never as decoration on its own.

```css
.d5-gradblob { position: relative; isolation: isolate; }
.d5-gradblob::before { content: ""; position: absolute; z-index: -1; top: -12%; right: -18%; width: 85%; aspect-ratio: 1 / 1; background: linear-gradient(135deg, #FF9A3C, #FF4F7B); border-radius: 62% 38% 46% 54% / 60% 44% 56% 40%; }
@media (max-width: 767px) { .d5-gradblob::before { width: 120%; right: -40%; } }
```

**4.15 Breadcrumb and quick-link row.** When: inner pages (service detail, product). Breadcrumb 12px muted, 48px above the H1. Under the intro, a row: a pale pill label ("Snel naar:") followed by 3–4 accent links each with a 20px line icon, 32px apart. Build: text modules in a flex row; the pill through background and radius attributes.

## 5. Page architecture

### 5.1 Header variants

Header heights: 88–96px desktop, 72 tablet, 64 phone. Nav items 11–12px uppercase, tracked 0.12–0.16em, 32–40px apart; the active item marked by a 2–3 dot accent or a 1px rule under it, never a filled pill.

| Variant | When | Proportions |
|---|---|---|
| A. Transparent over a full-bleed photo | One strong photo carries the page (projects, buildings, finished work) | Logo left and nav right on the container edges; hero 85–100vh; a dark gradient over the top 25% and bottom 35% of the photo only |
| B. Split: tall panel carries the logo | Brand-led pages with packshots or a strong colour; inner pages stay variant C | Panel 30–35% of the viewport wide, starting at the gutter or flush left, from the very top down to the hero bottom (85–100vh); logo inside it 40px from top and left; nav on the white right part, right-aligned to the container; heading starts at 50% of the viewport |
| C. Solid light header on the content grid | Default for services, clinics, trades; every inner page | White or near-white bar; logo on the container edge (or on the content indent for a calmer look), nav right; hero photo below boxed to the container width or full-bleed |
| D. Round utility button | Language switch, search or the phone-width menu, in any variant | 36–40px circle, 1px border in ink or white, 11px label; the last item in the nav, 24px after it |

**Build in Divi 5.** Site-wide headers belong in a Theme Builder header layout: `save_template` with a `header` area (it is live site-wide: run the dry run, show it, write only after the user's yes), menu contents through `save_menu`, rendered by a menu module. Structure: one section, one row at container width, two columns (logo 1/4, menu 3/4, menu right-aligned). Background, padding, column widths and the menu's colours are attributes.

- **Variant A**: the header section must sit on top of the hero. Give it position absolute with z-index (Position group, check the shape with `get_attribute_reference`), or use the class below; text colour scheme for a dark background. Pages without a photo hero then need their own top padding, so apply this header only to templates whose pages all start with a photo hero, and keep variant C as the default template.
- **Variant B**: the panel cannot live in the header alone, because the header ends at about 96px. Use a transparent overlapping header (as A) whose logo column is exactly as wide as the hero's panel column, and let the page hero supply the panel: hero row at full width, columns 1/3 (panel: background colour or image, min-height 90vh) and 2/3 (heading, intro, buttons). Header row and hero row must use the same width, the same gutters and the same column split, or the logo slides off the panel. When only one or two pages use it, build the whole header inside the page hero instead and exclude those pages from the header template (`exclude_from`).
- **Variant C**: attributes only.

```css
.d5-header-over { position: absolute; top: 0; left: 0; right: 0; z-index: 20; background: transparent; }
.d5-hero-under { padding-top: 0; min-height: 90vh; }
@media (max-width: 980px) { .d5-header-over { position: relative; background: #1F2A44; } .d5-hero-under { min-height: 70vh; } }
```

On phones variant B collapses to C: the panel becomes a 200–260px band above the heading (packshots overlapping its bottom), the logo moves into the normal bar.

### 5.2 Section sequencing

A page is 7–9 sections, each **one idea** with one heading and one main element (a grid, a list, a photo, a form). Typical order:

1. Hero (variant A or B): title, one line, one or two actions.
2. Intro on white: eyebrow + heading + bold intro on the indent, plus one supporting element (icon grid, floating card), often with something overlapping from the hero.
3. Explanation: a product or work photo breaking out of a pale panel, or tabs/accordion on cards.
4. Full-bleed band: one photo, a pair of photos, or the dark band with a single statement or tabs.
5. Offer: hairline columns, cards with a photo top and round arrow buttons.
6. Process: numbered steps with pale numerals.
7. Proof: one real testimonial with a photo, or references; never a logo wall of invented names.
8. Closing CTA: a short heading and one button, often on a faded photo or as a card overlapping the footer.
9. Footer: dark or near-white, four columns, hairline above the legal line.

**Backgrounds** alternate white and the near-white tint; one dark band (or one photo band) per page plus the footer. Two adjacent sections may share a background only when an overlapping element or a hairline marks the change.

**Crossing boundaries** is what removes the "stacked boxes" look; use two or three per page, never on every edge: a card hanging over the next section; an image standing on two backgrounds; a panel that starts in one section and ends in the next; a pale offset panel behind a cut-out; a large numeral or outlined word bleeding off the viewport edge.

### 5.3 Grid

Think in 12 columns inside the 1280px container (column ≈ 70px, gutter 40px). The content indent is column 1: content starts on column 2.

| Layout | Desktop columns | Divi structure |
|---|---|---|
| Text section | text on 2–7, nothing on the right, or a small element on 9–12 | row 1280px; columns 2/3 + 1/3 with left padding = indent |
| Text + image | text 2–6, image 8–12 | columns 1/2 + 1/2, text column padded left by the indent, 80px gap |
| Text + bleeding image | text 2–6, image 7 to the viewport edge | row full width, columns 5/12 + 7/12; text column padding-left from 5.4 B; image column no padding |
| Panel + text (variant B hero) | panel 0–4, text 7–11 | row full width, columns 1/3 + 2/3, text column padding-left about 8% |
| Grid | 2–11 (1000px) or 2–12 | nested row at 1000px max-width, left-aligned, 2–3 columns, 40px gutter |
| Steps | numeral on 2, text 3–8 | per step columns 1/6 + 5/6 inside a 1000px row |

**Collapse rules.** Tablet (768–980): indent halves to 72px; text + image stays side by side only when the text is short, otherwise image goes on top; overlaps shrink to half; grids go to two columns. Phone (below 768): everything one column at the 20px gutter; the image comes first only in the hero and in bleeding layouts (as full-bleed, no radius); overlaps become 24px or none; floating cards and quote cards become ordinary cards below their photo; outlined text and decorative numerals hide; pale offset panels shrink to a band behind the top half of the image.

### 5.4 Overlap recipes

**A. Card over a section edge.** The card is the last module of section 1; attributes: margin-bottom −72px, position relative, z-index 2; section 1 bottom padding 0; section 2 top padding 72px + its normal padding. Tablet −48px, phone −24px (or 0 when the card holds a form). Sections must not clip overflow.

**B. Image bleeding to the viewport edge on one side.** Row at 100% width with no max-width and zero side padding; image column without padding, image width 100%, radius only on the inner corners. The text column aligns with the container through this class:

```css
.d5-align-left { padding-left: max(20px, calc((100vw - 1280px) / 2 + 140px)); padding-right: 64px; }
.d5-bleed-right img { display: block; width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 12px 0 0 12px; }
@media (max-width: 767px) { .d5-align-left { padding: 0 20px; } .d5-bleed-right img { border-radius: 0; } }
```

**C. Half-height background panel behind a row.** The row (cards, photo, packshots) sits half on a dark or tinted band and half on white. Attribute first: section background gradient with hard stops (band colour 0–55%, white 55–100%). Fallback:

```css
.d5-halfband { background: linear-gradient(to bottom, #1F2A44 0, #1F2A44 55%, #FFFFFF 55%, #FFFFFF 100%); }
@media (max-width: 767px) { .d5-halfband { background: linear-gradient(to bottom, #1F2A44 0, #1F2A44 35%, #FFFFFF 35%, #FFFFFF 100%); } }
```

**D. Element straddling header and hero (or hero and section 2).** Packshot, quote badge or play button half over an edge: on the module, attributes position relative, z-index 3 and a transform translateY of 50% (down over the lower edge) or −50% (up over the upper edge); the parent keeps its normal height. Plus the overlapping header of 5.1 for anything that must reach the top. Phone: translateY 25% or none.

```css
.d5-straddle { position: relative; z-index: 3; transform: translateY(50%); }
@media (max-width: 767px) { .d5-straddle { transform: translateY(20%); } }
```

**E. Closing CTA card overlapping the footer.** Last body section: white card, 48px padding, radius 12, soft shadow (4.13), margin-bottom −96px, position relative, z-index 5. Footer (Theme Builder footer layout or page footer section): top padding 96px + normal padding, position relative, z-index 1, so it paints below the card. Phone: −32px and 24px padding.

### 5.5 Why it reads as clean and professional

- Every element sits on one of very few vertical lines: container edge, content indent, grid columns.
- Whitespace between sections is about twice the whitespace inside them.
- Headings are light and small enough to leave space; hierarchy comes from spacing, weight of the intro and position.
- One accent colour, one radius, one shadow, one icon style across the page.
- Each section holds one idea and one main visual.
- Boundaries are crossed on purpose, two or three times, which turns stacked boxes into a composed page.
- Real photography, large and uncluttered; text never fights a busy image.
- Small details are finished: tracked uppercase labels, hairlines, aligned numbers, matching arrow buttons.

## 6. Do and don't

| Feels expensive | Feels like a template |
|---|---|
| Content indented from the logo edge, left-aligned | Everything centred in one 1080px column |
| Light 36–40px headings, small bold intro | Bold 56px headings everywhere, grey lorem intro |
| 128px+ between sections, tight groups inside | Uniform 60px padding on everything |
| One overlap per section boundary at most | Cards floating at random over every edge |
| Thin-line icons in hairline boxes | Filled, coloured, mixed-style icons |
| Shadows 60px wide at 0.2 opacity, ink-tinted | Black 10px shadows, borders and shadows together |
| Accent on 3–5 elements per screen | Accent on headings, icons, backgrounds and buttons |
| Real photo, full-bleed or cut out | Stock photo in a plain rounded box |
| Hairlines and numbers to structure lists | Bullets and boxes for every list |
| Small uppercase nav, generous letter-spacing | Big bold nav with background pills |

Never: three identical icon cards as the main content; centred text over a busy photo; more than one shaped image; outlined text for real content; gradients without a cut-out on top.

## 7. Applied to a local trade business

A tiler: the hero is a full-bleed photo of a finished bathroom or terrace (4.1) with the trade and town as the display title and one real fact (area served, years) under it; a quote card overlaps into the next section (4.3) with phone number and response time. Below, on the near-white band, an eyebrow-rule-heading opener (4.5) leads to the numbered process (4.7: visit, quote, tiling, cleanup) with pale numerals. Services sit in hairline-divided columns (4.8) — floors, walls, outdoor — each with a short `01 |` list of real jobs. A cut-out of a tile sample or tool breaks out of a pale panel (4.4) next to the guarantee text. Projects as large photos, not thumbnails. One accent (the brand colour) only on the call button, the rule and the active tab.
