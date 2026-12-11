# Flokka – serverversion (PHP + SQLite)

Samme funktioner som prototypen i Claude, men med rigtig login og regler, der håndhæves på serveren.

## Krav
PHP 8.0+ med udvidelserne pdo_sqlite og gd. Apache (cHosting har begge dele som standard).

## Installation på cHosting
1. Upload alle filer til en mappe på dit domæne, fx `rejser.enverdenaf.dk/flokka/`.
2. Kopiér `config.sample.php` til `config.php` og tilpas:
   - `invite_code`: sæt en kode, hvis kun inviterede skal kunne oprette sig.
   - `allow_self_plus`: `true` = testtilstand, hvor alle selv kan skifte til Plus. Sæt til `false`, når der kommer rigtig betaling.
   - `data_dir`: helst en mappe UDEN FOR web-roden (fx `/home/brugernavn/flokka-data`). Mappen skal kunne skrives af PHP.
3. Åbn siden i browseren og opret en konto. **Den første konto bliver administrator.**
4. Brug `admin.php` til at give Plus, udnævne moderatorer, spærre brugere og nulstille adgangskoder.
5. Brug HTTPS (gratis certifikat hos cHosting).

## Backup
Tag jævnlig backup af `data_dir` (databasen `flokka.sqlite` og mappen `uploads`).

## Kendte begrænsninger
- Ingen e-mailbekræftelse ved oprettelse. "Glemt adgangskode" sender et link via PHP's `mail()`. Sæt `base_url` og `mail_from` i `config.php` på serveren. Kan mailen ikke sendes, står linket i `data/mail.log`. Du kan også nulstille via admin.php.
- Beskeder er ikke krypteret i databasen.
- Skrifttyper hentes fra Google Fonts. Af hensyn til GDPR bør de lægges på egen server.
- Opdatering sker via polling (hvert 3. sekund), ikke ægte realtid.
- Man skal være logget ind for at læse.
- Ingen indbygget betaling. Plus styres via testtilstand eller admin.php.

## Udrulning med git push

`config.php` og `data/` ligger i `.gitignore`, så en push aldrig overskriver serverens opsætning eller brugernes data.
Lav `config.php` på serveren én gang (kopi af `config.sample.php`).

### Metode A: SSH på serveren (hvis cHosting giver SSH-adgang)
1. På serveren: `git init --bare ~/flokka.git`
2. Kopiér `deploy/post-receive` til `~/flokka.git/hooks/post-receive`, ret `WEBROOT`, og kør `chmod +x`.
3. Lokalt: `git remote add live ssh://BRUGER@SERVER/~/flokka.git`
4. Udrul: `git push live main`

### Metode B: GitHub + FTP (virker uden SSH)
1. Læg repoet på GitHub (privat), og tilføj secrets `FTP_SERVER`, `FTP_USER`, `FTP_PASS`, `FTP_DIR`.
2. Hver `git push origin main` uploader ændringerne via `.github/workflows/deploy.yml`.
