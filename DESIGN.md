---
name: DENTA+ Studio
description: Arabic-first and English clinic and platform workspaces
colors:
  frame: "#103e36"
  primary: "#10634f"
  on-primary: "#ffffff"
  secondary: "#cbded4"
  selected: "#c9f4a7"
  on-selected: "#103e36"
  canvas: "#ebf1ee"
  surface: "#ffffff"
  field: "#e6efeb"
  ink: "#132f2b"
  muted-foreground: "#4b645e"
  focus: "#146cbb"
typography:
  body:
    fontFamily: Manrope, IBM Plex Sans Arabic, sans-serif
    fontSize: 1.0625rem
    lineHeight: 1.5
rounded:
  control: 12px
  panel: 20px
  dialog: 24px
spacing:
  compact: 8px
  regular: 16px
  section: 24px
components:
  button-primary:
    backgroundColor: "{colors.primary}"
    textColor: "{colors.on-primary}"
    rounded: "{rounded.control}"
    padding: 10px 16px
---
# DENTA+ Studio

## Overview

Help an older operator identify the right person or record, take the next permitted action and find its result. [Product](PRODUCT.md) governs workflows. [Studio components](docs/UI_STUDIO_COMPONENTS.md) maps them to native source.

## Colors

The tokens above reflect screen defaults. Use [theme roles](public/assets/css/studio-theme.css) in code. Pair each fill with its foreground. Use forest for identity, green for the main action, sage for secondary tools and the frame pair while pressed. Reserve `--muted` for surfaces and `--muted-foreground` for text. Give statuses visible labels and distinguish unavailable data from zero.

## Typography

Use [screen scale](public/assets/css/studio-scale.css) and responsive `--text-page`. Keep patient names prominent, metadata at least 14px and phone inputs at least 1rem on small screens. Lead Arabic with IBM Plex Sans Arabic and normal tracking. Mirror layout with logical properties. Isolate the LTR brand, phones, dates and amounts. Use `bdi` for mixed names. Keep language switching one step.

## Layout

Lead with identity, date or scope and the frequent action. Give each follow-up task its own count and named action. Keep forms broad and size fields to content. Let names, descriptions and actions wrap. Keep dates and statuses compact. Confine horizontal scrolling to labelled, keyboard-accessible grids. On phones keep identity and direct record access visible.

## Elevation & Depth

Separate sections with spacing and filled, borderless panels. Keep patterns off forms, clinical work, money and evidence. Dim modal backgrounds. Blur is local to some dialogs, including `.action-dialog`. Respect reduced motion and forced colors.

## Components

Keep field boundaries and a visible focus ring on light and dark surfaces. Aim for 44px touch targets. Use named, familiar icons for utilities. Label care, identity, money and destructive actions with visible text. Omit disclosure triangles, carets and decorative chevrons. Use visible sections for routine tasks. Reserve labelled expanders with plus and minus for secondary details. Keep the native select and its keyboard behavior with the shared choice indicator. Preserve text selection, keyboard and modifier clicks on linked rows.
