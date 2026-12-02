# RestaurantManager

A restaurant management web app built for the **EMC PFE Challenge**, with a French interface branded **Maison**.

**Stack:** Symfony 7.4, Doctrine ORM, PostgreSQL 16, Twig, Stimulus, Turbo, and Docker Compose.

## Features

- Manage dishes, recipes, menus, pricing, and food-cost estimates.
- Take table orders, follow kitchen tickets, serve dishes, and close bills.
- Track ingredient stock, production, waste, and physical inventory.
- Manage suppliers, purchases, and stock receipts.
- Access dedicated manager, chef, and waiter workspaces with staff invitations.

## Quick start

Install Docker Desktop with Linux containers and Docker Compose, then run from the project directory:

```sh
docker compose up --build -d --wait --remove-orphans
```

Open [the application](http://localhost:8080/auth/login). Invitation emails appear in [Mailpit](http://localhost:8025).

Startup applies migrations and loads demo data when the database is empty, including **20 dishes, 50 ingredients, and 15 tables**.

## Demo accounts

These accounts are for the local demo only.

| Role | Email | Password |
| --- | --- | --- |
| Manager | manager@restaurant.test | Manager123! |
| Chef | chef@restaurant.test | Chef123! |
| Waiter | waiter@restaurant.test | Waiter123! |

## Documentation

- [Installation and configuration](docs/INSTALL.md)
- [Business rules and permissions](docs/BUSINESS-SERVICES.md)
- [Authentication and staff invitations](docs/IDENTITY.md)
