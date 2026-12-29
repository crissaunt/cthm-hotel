# Hotel PMS design system

Read this before making or changing any screen, component or style in `fe/`. Sections 1 to 9 are the design rules. "Current state of the code" at the end lists where the app does not match them yet.

## 1. Design direction

A modern, minimalist, professional SaaS dashboard look, based on the reference dashboard screenshot. Adapt its design language to a real hotel PMS; do not copy it blindly.

The interface should feel:

- Clean and organized.
- Professional and enterprise-ready.
- Minimal but information-rich.
- Easy to navigate for hotel front-office employees.
- Consistent across all modules.
- Focused on operational efficiency rather than decoration.

## 2. Brand colors

| Role | Value |
| --- | --- |
| Primary | `#35004B` |
| Primary hover | `#4B1760` |
| Primary light | `#F3EBF6` |
| Primary subtle | `#FAF7FB` |
| Main background | `#F8F8FA` |
| Card background | `#FFFFFF` |
| Main text | `#25232A` |
| Secondary text | `#77737D` |
| Border | `#E8E7EB` |

Semantic colors: success is green, warning is orange, danger is red, information is blue.

Use `#35004B` for primary buttons, active sidebar items, selected navigation and important brand elements. Do not use it for every element. Keep semantic status colors for room status, housekeeping, payments and operational alerts.

## 3. Application layout

One application shell everywhere: left sidebar for module navigation, top bar, main content area, consistent spacing and alignment.

Sidebar:

- About 240px wide on desktop, white background, subtle right border.
- Lucide icons.
- Active item: light purple background with `#35004B` text and icon.
- Supports collapsed navigation.
- Consistent navigation groups.

Top bar:

- Hotel logo and property name.
- Current page context.
- Current business date.
- Notification control.
- User avatar and profile dropdown.

## 4. Dashboard layout

Use a responsive CSS grid inspired by the reference, with card sizes that follow the importance of the information. Prioritize:

- Today's arrivals and departures.
- Current in-house guests.
- Room occupancy.
- Vacant and ready rooms.
- Housekeeping status.
- Early arrival queue.
- Pending operational tasks.
- Recent reservation activity.
- Financial summaries where appropriate.

Avoid excessive charts, oversized empty areas and unnecessary decorative graphics.

## 5. Component styling

**Cards:** white background, 10–14px radius, thin neutral border, 16–20px padding, very subtle shadow only when necessary.

**Buttons:** primary uses `#35004B`; secondary uses neutral backgrounds and borders; destructive actions use red. Consistent heights and spacing.

**Forms:** clear labels above inputs, consistent input heights, visible focus states, inline validation, properly grouped sections. Avoid overly dense forms.

**Tables:** compact but readable, clear column headers, consistent row heights, search, sorting, filtering and pagination, semantic status badges, contextual row actions.

**Dialogs:** clear title, short description, primary and secondary actions, confirmation for destructive operations.

## 6. Typography

Inter is the primary font.

| Use | Size |
| --- | --- |
| Page titles | 24–28px (`text-2xl` to `text-4xl`) | Done on the front desk, where titles use the same name as the menu; some screens in other areas still use `text-lg` or `text-xl` |
| Section titles | 16–18px |
| Card titles | 14–16px |
| Body text | 13–14px |
| Supporting text | 12px |
| KPI numbers | 26–32px |

Build hierarchy with font weight and spacing rather than excessive font sizes.

## 7. Interaction and UX

Every clickable element shows the hand cursor (`cursor: pointer`). `main.css` does this for links, buttons, selects, checkboxes and `role="button"`; add `cursor-pointer` to any other clickable row or box.

Implement consistent hover and focus states, toast notifications, loading, empty and error states, confirmation dialogs, keyboard-accessible controls, responsive layouts and clear active navigation states.

Frequently used hotel operations should be reachable without unnecessary navigation.

## 8. Implementation constraints

- Preserve existing business logic and backend functionality.
- Do not remove existing features or permissions.
- Do not invent operational data.
- Reuse existing components where appropriate.
- Keep the design consistent across all modules.
- Avoid unnecessary dependencies.
- Use reusable design tokens and shared components.
- Follow the existing project architecture and coding conventions.
- Do not turn the system into a generic real estate management application. This is a hotel PMS.

## 9. Design goal

Combine the visual simplicity of the reference screenshot with the operational clarity of a professional hotel management system. Prioritize readability, information hierarchy, consistency, accessibility and efficient front-office workflows. The brand identity consistently uses `#35004B`.

## Current state of the code

Checked 2026-12-29. Colors, font and text sizes are done: they are tokens in `fe/src/assets/main.css`, so use those classes and never a raw hex value or `text-[...]` size. Remove each row below once the app matches.

| Topic | Rule above | Code today |
| --- | --- | --- |
| Icons | Lucide | FontAwesome through `fe/src/icons.ts`; no Lucide package installed |
| Page background | `#F8F8FA` | Login and the front desk use the `canvas` token; other areas are white |
| App shell | Section 3 | The front desk (`FrontDeskLayout.vue`) is done; housekeeping, food and beverage, hotel and admin keep the old sidebars |
| Corners | 10–14px on cards | Login and every front desk page and panel are done (`rounded-xl` cards, `rounded-lg` controls, `rounded-md` small labels); other areas use `rounded-xs` or `rounded-sm` |
| Page titles | 24–28px (`text-2xl` to `text-4xl`) | Done on the front desk, where titles use the same name as the menu; some screens in other areas still use `text-lg` or `text-xl` |

`StatusBadge.vue` shows a booking, group or room block status in its color: Confirmed is blue, Checked In green, anything waiting amber, No Show and Cancelled red. `DashboardCard.vue` is the titled card with loading and error states; reuse it for new dashboard sections.

Change icons app-wide through `Icon.vue`, not one screen at a time. The other rows are done screen by screen as each one is redesigned. A small edit to a screen that is not redesigned yet keeps what that screen uses today for these rows and follows every other rule here.
