# Laravel for Go Application

This is a full-stack Laravel for Go application with an Inertia + React + TypeScript + Tailwind frontend.

## Project Layout

- `bootstrap/app.go` — Application options: routes, middleware, auth and database drivers.
- `routes/` — Route definitions.
- `app/` — Handlers, models and middleware.
- `database/migrations/` — Migrations.
- `resources/js/pages/` — Inertia React page components.

## Commands

- Run tests: `go test ./...`
- Run app commands: `laravel <command>` (e.g. `laravel migrate`)
- Build frontend assets: `npm run build`
