# From a Figma design to a Divi page

Use when the user hands over a Figma frame (a link or an image) and wants it built on the site.

## What is possible, said plainly

- **The divi5 server does not read Figma.** You do, with whatever your client has: a Figma connection (Figma's own MCP server or Dev Mode access) or a screenshot or export the user gives you. No connection and no image: ask for one. Do not build from a description of a design you cannot see.
- **A 1:1 copy is not promised.** Divi builds pages from sections, rows, columns and modules; Figma draws free shapes on a canvas. The result is the same design in Divi's terms: the same structure, colours, type and spacing, and close, not identical, pixels. Say this to the user before you start, not after.
- An image alone gives you looks but no values. Then you estimate sizes and colours: say so, and ask for the fonts and brand colours instead of guessing them.

## Ask the user first

1. The frame: a link to the exact frame (not the whole file) or an image of it at full size.
2. Is there a mobile frame, a tablet frame? If not, you derive them (step 7) and they should know that.
3. The fonts: their names, and whether they are Google Fonts or licensed for web use. A font without a web licence cannot go on the site; agree a replacement.
4. Which texts and images are final and which are stand-ins in the design.
5. Where it goes: a new page, or a redesign of an existing one (then `get_page` first).

## Steps

1. **Prepare as always** (SKILL.md section 1): `site_info`, `get_authoring_guide`, `get_design_system`. Note the site's enabled breakpoints from `site_info` (`breakpoints`).
2. **Read the frame.** With a Figma connection: the layer tree of the frame, its auto-layout settings (direction, gap, padding, alignment), the colour and text styles, the frame width. From an image: list the sections top to bottom and estimate. Write down:
   - the frame width and the content width (the widest text or grid block);
   - every colour with its role (background, text, accent);
   - every text style: family, weight, size, line height, letter spacing, and where it is used (H1, H2, body, button, eyebrow);
   - the spacing steps that repeat (section padding, gaps between heading, text and content).
3. **Record the design before building.** Colours, fonts, type scale and spacing go into the design system (`set_design_system`, after the user's yes when it changes an existing one), then `apply_design_system_to_divi` (dry run, show, apply). Button, card and heading styles that repeat become presets (`create_starter_presets`, `save_preset`; read the `variables` guide topic). From here on every colour and font in a layout is a variable reference, never a hex value copied from Figma.
4. **Map layers to Divi.** One row of this table per layer; anything that does not fit goes on the manual list (below).

   | In Figma | In Divi |
   |---|---|
   | Top-level band of the frame (full width) | `divi/section`, background on the section |
   | Horizontal auto-layout with children side by side | `divi/row` with one `divi/column` per child; widths from the children's share of the frame |
   | Vertical auto-layout | a column: modules stack; the auto-layout gap becomes the module spacing or the column's flex `rowGap` |
   | Auto-layout gap, padding, alignment, wrap | the layout group (`module.decoration.layout`: flex direction, gaps, alignItems, justifyContent, wrap) and spacing; look the shape up with `get_attribute_reference` |
   | A grid of equal cards | a row with a column structure, or a grid layout on the row or a `divi/group` |
   | Text layer | `divi/heading` (one heading) or `divi/text` (prose); never a text as an image |
   | Rectangle with fill, radius, shadow behind content | the background, border radius and box shadow of the section, column or group; not a separate module |
   | Image fill or image layer | `divi/image`, or a background image when text sits on it |
   | Button component | `divi/button` with the button preset |
   | Icon | an icon of Divi's icon picker (`search_icons` when the server has it), or the exported SVG as an image |
   | Repeated component (card, review, step) | the purpose-built module when there is one (`get_module_starter`: blurb, testimonial, icon list, accordion, pricing table), else the same group of modules each time |
   | Fixed aspect ratio, image crop, blur behind a panel | native options first: read the `divi_features` guide topic for what this site's Divi version has |
   | Popup, off-canvas menu | a canvas with an interaction (the `canvas` guide topic, when the server has it) |

   Sizes: use the frame's values for type and spacing through the design system; give widths as shares of the row or as a max width, not as fixed pixels from the canvas.
5. **Images.** Export each image from Figma at 2x (photos as JPG or WebP, flat graphics as SVG or PNG), give each a descriptive file name and alt text, and upload them with `get_upload_link` and the command it returns (SKILL.md section 3). Stand-in photos in the design are not content: ask for the real ones, or use what `list_media` has.
6. **Build as a draft**, section by section (SKILL.md section 4), top to bottom in the frame's order. `validate_layout` when unsure.
7. **Tablet and phone.** With a mobile frame: read its sizes and stacking and write them at `phone` (and `tablet` when there is a tablet frame). Without one, derive it from the desktop frame:
   - columns stack in reading order; a 3- or 4-column grid goes to two columns on tablet and one on phone;
   - type and section padding take the tablet and phone steps of the design system;
   - side padding shrinks to the site's gutter; nothing keeps a fixed pixel width;
   - hide nothing unless the design says so.
   Use only breakpoints that are enabled on this site (`site_info`; the `breakpoints` guide topic). A design with a frame for a width the site has no breakpoint for: tell the user; switching a breakpoint on is their step in the Visual Builder.
8. **Compare.** `get_preview_link`, then screenshot at the frame's own width (often 1440px) and at 390px, plus one width inside every other enabled breakpoint. Put each screenshot beside the frame and go band by band: order, alignment, type sizes, spacing, colours, image crops. Fix the differences in one batch and look again; stop after three rounds and list what still differs.
9. **Before handing over**: `check_page_ready` (no error left), `audit_seo`, then the report.

## What stays manual work

Say these out loud when the design has them; do not fake them.

- **Custom vector shapes and illustrations**: export them as SVG and place them as images. Divi does not redraw paths. Simple shapes (blobs, arches, slants) can come from [shapes.md](shapes.md).
- **Blend modes, masks and effects Divi has no option for**: check `get_attribute_reference` for filters and background blend first; what is missing becomes an exported image or is left out, with the user's agreement.
- **Prototypes and animations**: Figma's prototype links and smart-animate do not transfer. Rebuild only the motion that matters with Divi's animation, scroll effects and interactions (`get_effect_recipe`).
- **Fonts without a web licence**: not usable. Agree a Google Font that is close.
- **Absolute positioning and overlaps everywhere**: one deliberate overlap per boundary works (position and z-index); a canvas of freely placed layers has to be restructured into rows and columns.
- **Text set as outlines, text in images**: retype it as real text.
- **Component variants and states**: build the default; add hover from the design when it is specified; other states only on request.

## Report

What was built from which frame, the preview link, the widths you compared at, a short list of where the page differs from the frame and why, the manual-work items that are still open, and what the user has to supply (fonts, final photos, texts).
