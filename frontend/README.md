# Vue 3 + Vite

This template should help get you started developing with Vue 3 in Vite. The template uses Vue 3 `<script setup>` SFCs, check out the [script setup docs](https://v3.vuejs.org/api/sfc-script-setup.html#sfc-script-setup) to learn more.

Learn more about IDE Support for Vue in the [Vue Docs Scaling up Guide](https://vuejs.org/guide/scaling-up/tooling.html#ide-support).

## Authentication

The bearer token is stored in `sessionStorage` for the current browser tab. On startup,
the app verifies it with `/me` before allowing navigation. Closing the tab ends the
local session; logout also asks the API to revoke the token. If verification fails
because the API is unavailable, the app offers a retry without discarding the token.

Registration creates an account but does not sign it in. Route guards are a UI
convenience only; the API enforces authentication and admin authorization. API
services for protected endpoints must set Axios request option `requiresAuth: true`
so a 401 for the current token clears the session. Public auth requests use
`auth: false` and cannot invalidate an existing session.

## Bookings

Ticket selections are scoped to the signed-in user in memory. An unresolved
booking attempt (user ID, idempotency key, normalized request payload, and display
snapshot) is kept in `sessionStorage` for that tab so it can be verified after a
reload. It contains no authentication token. Reloading never submits it
automatically; retry sends the original key and payload. The attempt remains
available after network, timeout, processing, server, or invalid-response errors.
Only a response that the API contract identifies as a definitive rejection
releases it for a new request.

The event page keeps the unresolved request snapshot separate from the current
selection. Its snapshot total reflects the prices shown when the original request
was sent; the API remains authoritative for booking prices and inventory.

Run the frontend tests with `node --test` from the frontend folder.

## Admin events

The admin UI can create drafts and edit, publish, or cancel events created in
the current admin session. It uses the event returned by each mutation as the
latest available data. The backend does not expose an admin event list or
detail endpoint, so this session-only list is incomplete and is lost on reload
or when leaving the admin area. Existing events cannot be reopened; public
endpoints only expose published events and are not used as a substitute.
If a mutation's result is uncertain, further changes to that event are blocked
because the UI cannot reload its authoritative state.
