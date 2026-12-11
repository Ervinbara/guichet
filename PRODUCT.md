# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

- **Buyers** (primary for the interface): people who want seats for a concert, a play or a conference, often at the exact moment a high-demand sale opens, frequently on a phone. Their job: find the event, get through the crowd, book, pay, get their tickets.
- **Recruiters and technical reviewers** (the reason the project exists): they open the site from a portfolio or GitHub link and should understand within seconds that it is a credible product, then find how it holds a flash sale.

## Product Purpose

Guichet is a ticketing platform built for flash sales: thousands of buyers arriving within seconds for a limited number of seats. It is a portfolio project by a backend developer (Symfony). Success: a buyer completes a purchase without friction, and a reviewer leaves convinced the system never oversells and stays fast under load.

## Positioning

What it does that an ordinary storefront does not: atomic stock reservation (zero overselling, measured: 0 vs 1,568 oversold seats for naive code), a virtual waiting room that admits buyers in arrival order and shows their position, idempotent payment confirmation, expiring reservations, signed QR-code tickets. Measured: 15,000 visitors in 10 seconds on 4 cores, 0 errors.

## Operating Context

- Buyer flow: home (upcoming events) → event page → waiting room (only for high-demand events) → booking form → payment (simulated in the demo, Stripe Checkout otherwise) → order page → PDF tickets.
- Public pages (home, event page) are served from a shared HTTP cache for 2 seconds: they must never contain per-user data. The waiting room, booking, payment and order pages are personal and not cached.
- Seats are held 30 minutes while the buyer pays; unpaid orders return to sale automatically.
- Reviewers arrive from GitHub or a portfolio, usually on desktop.

## Capabilities and Constraints

- Symfony 7.4 LTS, Twig templates, one plain CSS file (`public/css/app.css`), a tiny vanilla JS file for the waiting room. No front-end build step, no Node pipeline, no heavy JS framework.
- French interface.
- Fixed contracts the design must keep: routes, form field names, and test selectors (`.event-card`, `.badge`, `.total`, `[data-position]`, `[data-state]`, `.waiting-room`, button labels « Réserver », « Continuer vers le paiement », « Payer », « Télécharger les billets (PDF) »).
- The PDF ticket is rendered by Dompdf (limited CSS: tables, no flexbox/grid, DejaVu fonts).
- Payment is simulated in the demo; no real money moves.

## Brand Commitments

- Name: **Guichet** (French for ticket counter / box office).
- Voice: plain, precise French; honest about limits (no invented performance or customer claims).

## Evidence on Hand

- Real measurements: `docs/benchmarks/concurrence-vente-flash.md`, `docs/benchmarks/montee-en-charge.md`.
- Architecture decisions: `docs/adr/0001`–`0005`.
- Events, venues, descriptions and posters are **fictional demo content** (approved by the owner); they must be labelled as such on the site. No real artists, venues used as endorsements, testimonials, customers or press may be invented.

## Product Principles

1. The buyer never wonders what is happening: position in queue, seats held, time left, payment status are always explicit.
2. Fairness is visible: arrival order, no advantage to whoever reloads most.
3. Prove, don't claim: every technical claim links to a measurement or the code.
4. Fast by construction: pages stay light enough to be served thousands of times per second.

## Accessibility & Inclusion

- Mobile-first buyer flow; WCAG 2.1 AA contrast and keyboard access; queue position announced to assistive technology (`aria-live`); respects `prefers-reduced-motion`.
