HEARTLINK — Render + PHP + MySQL starter

DEPLOYMENT ARCHITECTURE
- Render Web Service: PHP 8.3 + Apache, built from Dockerfile.
- External MySQL-compatible database: TiDB Cloud or another managed MySQL provider.
- GitHub: source repository and automatic deployment.
- OpenAI API: AI personality chat (API usage is billed separately).

FILES
- index.php: application
- database.sql: schema and starter AI personalities
- Dockerfile: Render PHP/Apache image
- apache-render.conf: Apache virtual host
- .dockerignore: Docker build exclusions

1. DATABASE
Create a MySQL-compatible database with your provider. Import database.sql using its SQL console or a compatible client. If your provider already creates a database for you, remove the first two lines (CREATE DATABASE and USE) and import into the selected database. Record the host, database name, username and password. Use TLS/SSL if required by your database provider.

2. GITHUB
Create a new repository named heartlink. Upload these files to its root:
index.php
database.sql
Dockerfile
apache-render.conf
.dockerignore
README.txt

Do not upload an .env file or API keys.

3. RENDER
- Open https://dashboard.render.com/
- Choose New +, then Web Service.
- Connect the HeartLink GitHub repository.
- Runtime/Language: Docker.
- Dockerfile Path: ./Dockerfile
- Choose a service plan. Free web services may sleep after inactivity.
- Create the service.

4. RENDER ENVIRONMENT VARIABLES
In the Render service, open Environment and add:
DB_HOST = your database hostname
DB_NAME = your database name
DB_USER = your database username
DB_PASS = your database password
OPENAI_API_KEY = your OpenAI API key
OPENAI_MODEL = gpt-4.1-mini

Use the exact database credentials from your database provider. Never paste secrets into GitHub or public source files. Save and deploy.

5. OPEN THE RENDER URL
Wait for the deploy to finish, then open the onrender.com URL. Register an adult test account and complete its profile. Register a second account to test the real-member directory. Test AI chat only after the API key is configured.

IMPORTANT
- Render's default filesystem is ephemeral. This starter stores database records in external MySQL; do not store user-uploaded photos on the container filesystem. Use object storage for profile photos before enabling uploads.
- Render supports PHP using Docker. PHP is not one of Render's native language runtimes.
- This starter has no verified Paystack checkout, recurring subscription billing, paid coin purchases, full member-to-member chat, photo upload, matching/likes, admin dashboard or production moderation workflow yet.
- Gift catalogue and wallet balance are a starter foundation, not a complete payment product. Do not sell coins until a server-side verified payment flow is implemented.
- AI personalities are visibly disclosed as AI. Do not disguise AI accounts as human members.
- Before public launch, add email verification, password recovery, rate limiting, block/report, privacy controls, account deletion, secure admin access, moderation and legal review for the countries served.
