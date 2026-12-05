# Tests e2e temps réel (Playwright)

Vérifient, avec plusieurs navigateurs en parallèle (un admin + des membres), que chaque parcours
est mis à jour **sans rechargement de page** via Mercure. Ils tournent contre l'image de production
(FrankenPHP + Mercure intégré).

Ces tests ne sont **pas** dans la CI : le contrat temps réel y est verrouillé par des tests PHPUnit
(`tests/Functional/RealtimeContractTest.php`). Les e2e servent à valider le rendu navigateur
(Turbo, EventSource) en local, avant une évolution du parcours.

```bash
docker build -t agsf:e2e .
docker run -d --name agsf-e2e -p 8089:80 \
  -e APP_ENV=prod -e APP_SECRET=e2e-secret-e2e-secret-e2e-secret \
  -e ADMIN_PASSWORD_HASH="$(php -r 'echo password_hash("admin", PASSWORD_BCRYPT);')" \
  -e MERCURE_JWT_SECRET=e2e-mercure-secret-at-least-32-characters-long! \
  -e MERCURE_URL=http://localhost/.well-known/mercure \
  -e MERCURE_PUBLIC_URL=http://localhost:8089/.well-known/mercure \
  agsf:e2e

cd e2e && npm install && npx playwright install chromium && npx playwright test
```

Variables : `E2E_BASE_URL` (défaut `http://localhost:8089`), `E2E_ADMIN_USER` / `E2E_ADMIN_PASSWORD`
(défaut `admin` / `admin`), `E2E_WORKERS` (défaut 4). Ne jamais viser la production : les tests créent des sessions.
