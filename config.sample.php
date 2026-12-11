<?php
// Kopiér denne fil til config.php og tilpas værdierne.
return [
    // Hvor databasen og de uploadede billeder gemmes. Bedst uden for web-roden.
    // Ligger mappen inde i web-roden, beskytter .htaccess den (virker på Apache).
    'data_dir' => __DIR__ . '/data',

    // Tidszone bruges til "i dag" ved beskedgrænser.
    'timezone' => 'Europe/Copenhagen',

    // Hvis udfyldt, skal nye brugere indtaste koden for at oprette en konto.
    // Brug det til en lukket testperiode. Tom streng = alle kan oprette sig.
    'invite_code' => '',

    // TESTTILSTAND: lader hver bruger skifte mellem Normalt og Plus på Plus-siden.
    // Slå fra (false), når der er rigtig betaling. Så ændres Plus kun i admin.php.
    'allow_self_plus' => true,

    // Normale medlemmer: antal beskeder de kan sende og læse pr. dag.
    'free_send' => 2,
    'free_read' => 2,

    // Glemt adgangskode: afsender og adresse i mailen. Tom base_url = udledes af domænet.
    // Sæt base_url (fx 'https://rejser.enverdenaf.dk/flokka') på den rigtige server.
    'mail_from' => '',
    'base_url' => '',

    // Vis tekniske fejlbeskeder i browseren. Brug kun under opsætning/test.
    'debug' => true,

    // Maks. antal uploadede billeder pr. bruger (profilbillede + galleri).
    'max_assets_per_user' => 40,
];
