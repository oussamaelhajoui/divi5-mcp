# Shapes: blobs, masks and section dividers (pure CSS)

Use this file when a page needs organic photo shapes, shaped cards or soft section edges. Put the CSS into the page-level CSS, add the `d5-` class to the Divi module (the class lands on the module wrapper; the rules below target the `img` inside) or to the section. Recipes are adapted from Temani Afif's css-shape.com and css-generators.com, CSS-Tricks and Bram.us; source URLs sit above each block. Every snippet uses plain CSS only, with no external assets and no markup.

## 1. When to use shapes

- Pick one shape language per page (soft blobs, or arches, or slants), never a mix.
- Shape at most one or two images per page, typically the hero or one story image. Never every image.
- Keep faces and the subject inside the visible area; set `object-position` if the crop cuts them.
- Use a divider only where two bands have different background colours, and keep amplitude low (24-64px).
- Avoid starbursts, multi-lobed cartoon blobs, rainbow colours and animated shapes on more than one element.
- Take colours from the site's design system via a custom property, never hard-code a new hue.
- Check the result at 1440px and 390px before finishing.

## 2. Blob photo shapes

How the 8 values work: the four values before the slash are horizontal radii for top-left, top-right, bottom-right, bottom-left (clockwise); the four after the slash are the matching vertical radii, so each corner becomes an ellipse and the four ellipses meet to form the outline. Keep opposite corners summing near 100% (for example 58% + 42%) to avoid flat spots; larger gaps between values make the blob more expressive. Percentages depend on the box, so always set `aspect-ratio`.

Sources: https://css-tricks.com/css-blob-recipes/ and https://www.bram.us/2021/12/26/organic-blobs-in-css-with-border-radius/ (visual generator linked there: https://9elements.github.io/fancy-border-radius/).

Calm (default choice):

```css
.d5-blob-pebble img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 54% 46% 52% 48% / 48% 54% 46% 52%;
}
```

```css
.d5-blob-soft img {
  display: block; width: 100%;
  aspect-ratio: 4 / 5; object-fit: cover;
  border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%;
}
```

```css
.d5-blob-stone img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 63% 37% 54% 46% / 55% 48% 52% 45%;
}
```

More expressive (use sparingly):

```css
.d5-blob-wave img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 40% 60% 55% 45% / 55% 40% 60% 45%;
}
```

```css
.d5-blob-drop img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 30% 70% 70% 30% / 30% 30% 70% 70%;
}
```

```css
.d5-blob-bold img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 40% 60% 60% 40% / 70% 30% 70% 30%;
}
```

Background or section variant: put the same `border-radius` on the element that carries the background image, plus `overflow: hidden; background-size: cover; background-position: center; aspect-ratio: 1 / 1;`.

Truly organic outline with `shape()` (path from https://css-tricks.com/css-blob-recipes/; generator at https://css-generators.com/blob/). Support: Chrome and Edge 135+, Safari 18.4+, Firefox only in very recent versions, so the `border-radius` version is the fallback and `@supports` swaps it.

```css
.d5-blob-organic img {
  display: block; width: 100%;
  aspect-ratio: 0.925; object-fit: cover;
  border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%;
}
@supports (clip-path: shape(from 0 0, line to 10% 10%)) {
  .d5-blob-organic img {
    border-radius: 0;
    clip-path: shape(
      from 91.52% 26.2%,
      curve to 93.52% 78.28% with 101.76% 42.67% / 103.09% 63.87%,
      curve to 44.11% 99.97% with 83.95% 92.76% / 63.47% 100.58%,
      curve to 1.45% 78.42% with 24.74% 99.42% / 6.42% 90.43%,
      curve to 14.06% 35.46% with -3.45% 66.41% / 4.93% 51.38%,
      curve to 47.59% 0.33% with 23.18% 19.54% / 33.13% 2.8%,
      curve to 91.52% 26.2% with 62.14% -2.14% / 81.28% 9.66%
    );
  }
}
```

Optional slow morph between two radius sets (apply to the `border-radius` blobs only, not `shape()`):

```css
@keyframes d5-morph {
  0%, 100% { border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%; }
  50% { border-radius: 46% 54% 56% 44% / 56% 44% 56% 44%; }
}
.d5-blob-morph img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%;
  animation: d5-morph 16s ease-in-out infinite;
}
@media (prefers-reduced-motion: reduce) {
  .d5-blob-morph img { animation: none; }
}
```

Phone: blobs crop little at 390px; for tall ratios use `aspect-ratio: 1 / 1` under `max-width: 600px` so the image does not become huge.

## 3. Geometric photo shapes

```css
.d5-arch img {
  display: block; width: 100%;
  aspect-ratio: 3 / 4; object-fit: cover;
  border-radius: 999px 999px 0 0;
}
.d5-pill img {
  display: block; width: 100%;
  aspect-ratio: 1 / 2; object-fit: cover;
  border-radius: 999px;
}
.d5-circle img {
  display: block; width: 100%;
  aspect-ratio: 1 / 1; object-fit: cover;
  border-radius: 50%;
}
.d5-corner img {
  display: block; width: 100%;
  aspect-ratio: 4 / 3; object-fit: cover;
  border-radius: 16px 16px 16px 180px;
}
@media (max-width: 600px) {
  .d5-corner img { border-radius: 12px 12px 12px 90px; }
  .d5-pill img { aspect-ratio: 3 / 4; }
}
```

Slanted edge, notched corner and soft fade (polygon and mask):

```css
.d5-slant img {
  display: block; width: 100%;
  aspect-ratio: 4 / 3; object-fit: cover;
  clip-path: polygon(0 0, 100% 0, 100% 88%, 0 100%);
}
.d5-notch img {
  display: block; width: 100%;
  aspect-ratio: 4 / 3; object-fit: cover;
  clip-path: polygon(0 0, calc(100% - 40px) 0, 100% 40px, 100% 100%, 0 100%);
}
.d5-fade img {
  display: block; width: 100%;
  aspect-ratio: 16 / 9; object-fit: cover;
  -webkit-mask-image: linear-gradient(#000 60%, #0000);
          mask-image: linear-gradient(#000 60%, #0000);
}
@media (max-width: 600px) {
  .d5-notch img { clip-path: polygon(0 0, calc(100% - 24px) 0, 100% 24px, 100% 100%, 0 100%); }
}
```

Window (arch with an inner ring; set the wrapper colour with `--d5-accent`):

```css
.d5-window {
  --d5-accent: currentColor;
  border: 2px solid var(--d5-accent);
  padding: 10px;
  border-radius: 999px 999px 0 0;
}
.d5-window img {
  display: block; width: 100%;
  aspect-ratio: 3 / 4; object-fit: cover;
  border-radius: 999px 999px 0 0;
}
```

## 4. Offset decoration behind a photo

Pass the design system colour in with `--d5-accent`. The wrapper creates its own stacking context, so `z-index: -1` stays behind the image but never goes behind the section background. The wrapper must not have `overflow: hidden`.

```css
.d5-offset {
  --d5-accent: #e8dcc8;
  position: relative; isolation: isolate;
  margin: 0 6% 6% 0;
}
.d5-offset::before {
  content: ""; position: absolute; inset: 0; z-index: -1;
  background: var(--d5-accent);
  border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%;
  transform: translate(8%, 8%);
}
.d5-offset img {
  display: block; width: 100%;
  aspect-ratio: 4 / 5; object-fit: cover;
  border-radius: 58% 42% 46% 54% / 50% 56% 44% 50%;
}
@media (max-width: 600px) {
  .d5-offset { margin: 0 4% 4% 0; }
  .d5-offset::before { transform: translate(5%, 5%); }
}
```

Block variant: replace both radii with `20px` and use `transform: translate(14px, 14px)`; a ring variant uses `background: none; border: 2px solid var(--d5-accent)`.

## 5. Section dividers

Divi 5 has built-in section dividers as attributes: call `get_attribute_reference` for `module.advanced.dividers` and prefer them when they fit. Use the CSS below only for shapes Divi does not offer.

Method: a pseudo-element painted in the neighbouring band's colour sits inside the section edge, so nothing is clipped. Add the base once, then classes on the section: `d5-edge-bottom` (uses `--d5-next`, the colour of the following band) and/or `d5-edge-top` (uses `--d5-prev`), plus one shape class. Set the colour variables on the section to the design system colours. Bottom padding is raised by the divider height so content never sits under the shape; if Divi's own padding fights this, the `!important` keeps it, or instead set the section padding in Divi to at least the divider height plus normal spacing.

```css
.d5-edge { --d5-h: 56px; --d5-w: 240px; --d5-prev: #fff; --d5-next: #fff; position: relative; }
.d5-edge-bottom::after, .d5-edge-top::before {
  content: ""; position: absolute; left: 0; right: 0; height: var(--d5-h);
  pointer-events: none; z-index: 1;
}
.d5-edge-bottom::after { bottom: -1px; background: var(--d5-next); }
.d5-edge-top::before { top: -1px; background: var(--d5-prev); transform: scaleY(-1); }
.d5-edge-bottom { padding-bottom: calc(var(--d5-h) + 2rem) !important; }
.d5-edge-top { padding-top: calc(var(--d5-h) + 2rem) !important; }
@media (max-width: 600px) {
  .d5-edge { --d5-h: 32px; --d5-w: 160px; }
}
```

Gentle wave (original construction after the wavy masks on https://css-generators.com/wavy-shapes/; two ellipse layers, one tile per wave):

```css
.d5-wave::before, .d5-wave::after {
  -webkit-mask:
    radial-gradient(ellipse calc(var(--d5-w) / 4) calc(var(--d5-h) / 2) at 25% 50%, #000 98%, #0000 100%) 0 0 / var(--d5-w) 100% repeat-x,
    radial-gradient(ellipse calc(var(--d5-w) / 4) calc(var(--d5-h) / 2) at 75% 0, #0000 98%, #000 100%) 0 100% / var(--d5-w) 50% repeat-x;
          mask:
    radial-gradient(ellipse calc(var(--d5-w) / 4) calc(var(--d5-h) / 2) at 25% 50%, #000 98%, #0000 100%) 0 0 / var(--d5-w) 100% repeat-x,
    radial-gradient(ellipse calc(var(--d5-w) / 4) calc(var(--d5-h) / 2) at 75% 0, #0000 98%, #000 100%) 0 100% / var(--d5-w) 50% repeat-x;
}
```

Single curve, convex (next band bulges up) and concave (next band is scooped):

```css
.d5-curve-convex::before, .d5-curve-convex::after {
  -webkit-mask: radial-gradient(ellipse 50% 100% at 50% 100%, #000 99.5%, #0000 100%);
          mask: radial-gradient(ellipse 50% 100% at 50% 100%, #000 99.5%, #0000 100%);
}
.d5-curve-concave::before, .d5-curve-concave::after {
  -webkit-mask: radial-gradient(ellipse 50% 100% at 50% 0, #0000 99.5%, #000 100%);
          mask: radial-gradient(ellipse 50% 100% at 50% 0, #0000 99.5%, #000 100%);
}
```

Slant, scalloped teeth (set `--d5-h` to the tooth radius, 12-18px, so the half circles fit) and soft irregular torn edge (polygon, keep `--d5-h` 28-40px):

```css
.d5-slant::before, .d5-slant::after {
  clip-path: polygon(0 100%, 100% 0, 100% 100%);
}
.d5-scallop::before, .d5-scallop::after {
  --d5-h: 14px;
  -webkit-mask: radial-gradient(circle var(--d5-h) at 50% 100%, #000 98%, #0000 100%) 0 0 / calc(var(--d5-h) * 2) 100% repeat-x;
          mask: radial-gradient(circle var(--d5-h) at 50% 100%, #000 98%, #0000 100%) 0 0 / calc(var(--d5-h) * 2) 100% repeat-x;
}
.d5-torn::before, .d5-torn::after {
  clip-path: polygon(0 55%, 4% 30%, 8% 50%, 13% 20%, 18% 45%, 23% 25%, 29% 55%, 34% 35%, 40% 60%, 46% 30%, 52% 50%, 58% 22%, 64% 48%, 70% 28%, 76% 58%, 82% 32%, 88% 52%, 94% 26%, 100% 45%, 100% 100%, 0 100%);
}
```

Note: `.d5-scallop` sets `--d5-h` on the pseudo-elements only, so reserve matching section padding by also setting `--d5-h: 14px` on the section.

## 6. Shaped cards

Ticket with side notches (idea from the scooped-corner masks on https://css-generators.com/custom-corners/). Masks clip `box-shadow`; put the shadow on a parent via `filter: drop-shadow`.

```css
.d5-ticket {
  --d5-c: 18px;
  -webkit-mask-image:
    radial-gradient(circle var(--d5-c) at 0 50%, #0000 98%, #000),
    radial-gradient(circle var(--d5-c) at 100% 50%, #0000 98%, #000);
          mask-image:
    radial-gradient(circle var(--d5-c) at 0 50%, #0000 98%, #000),
    radial-gradient(circle var(--d5-c) at 100% 50%, #0000 98%, #000);
  -webkit-mask-composite: source-in;
          mask-composite: intersect;
}
.d5-ticket-shadow { filter: drop-shadow(0 8px 16px rgba(0, 0, 0, 0.12)); }
```

Scooped corner card (top-left and bottom-right):

```css
.d5-scoop {
  --d5-c: 28px;
  -webkit-mask-image:
    radial-gradient(circle var(--d5-c) at 0 0, #0000 98%, #000),
    radial-gradient(circle var(--d5-c) at 100% 100%, #0000 98%, #000);
          mask-image:
    radial-gradient(circle var(--d5-c) at 0 0, #0000 98%, #000),
    radial-gradient(circle var(--d5-c) at 100% 100%, #0000 98%, #000);
  -webkit-mask-composite: source-in;
          mask-composite: intersect;
}
```

## 7. Don'ts and pitfalls

- `clip-path` and `mask` cut off `box-shadow` and borders; use `filter: drop-shadow(...)` on a wrapper around the shaped element instead.
- Border-radius percentages follow the box ratio; always pair with `aspect-ratio` and `object-fit: cover`.
- Safari needs `-webkit-mask` alongside `mask`; keep both, prefixed one first.
- `shape()` is new: always ship the `border-radius` fallback inside `@supports`, and never rely on it alone.
- Do not animate `clip-path` or `shape()`; animate `border-radius` only, slowly, on one element, and honour `prefers-reduced-motion`.
- `overflow: hidden` on a Divi column or row clips offset decorations and divider overlap; remove it or move the decoration inside.
- Shapes are decorative and carry no meaning; alt text on images is still required.
- Never let a shape hide text, faces or calls to action; give dividers enough section padding.
- Verify every shape in the preview at 1440px and 390px; reduce `--d5-h`, radii and offsets on phones if anything looks cramped or crops the subject.
