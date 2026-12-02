# Run Maison with Docker

Install **Git** and **Docker Desktop** with Linux containers and Docker Compose.
Start Docker Desktop, then run:

```sh
git clone https://github.com/Piktoss/RestaurantManager.git
cd RestaurantManager
docker compose up --build -d --wait --remove-orphans
```

The first build may take a few minutes. Docker starts the app, PostgreSQL and
Mailpit, applies migrations, and loads demo data only when the database is empty.

- **Application:** [http://localhost:8080/auth/login](http://localhost:8080/auth/login)
- **Invitation inbox (Mailpit):** [http://localhost:8025](http://localhost:8025)

## The three roles

- **Manager** (`/gestion`): manages dishes, recipes, menus, prices, suppliers,
  purchases and inventories. Invites or deactivates employees, views food costs
  and margins, and can also perform kitchen and table-service actions.
- **Chef** (`/cuisine`): follows kitchen tickets and marks dishes as preparing
  or ready. Views recipes and stock, produces preparations and records waste.
- **Waiter** (`/salle`): opens table orders, adds dishes or menus, serves ready
  dishes and closes bills. Can cancel pending items; cancellation after
  preparation starts requires a chef or manager.

## Demo logins

| Role | Email | Password |
| --- | --- | --- |
| Manager | manager@restaurant.test | Manager123! |
| Chef | chef@restaurant.test | Chef123! |
| Waiter | waiter@restaurant.test | Waiter123! |

These accounts are for the local demo. Login opens the workspace for your role.

To stop the app, run `docker compose down`. Database data is preserved;
run the startup command again to resume.
