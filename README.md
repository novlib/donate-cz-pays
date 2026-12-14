# Donate CZ – Pays

Add-on pluginu [Donate CZ](https://github.com/novlib/Donate-cz): platební brána **Pays**. Do verze 1.0.7 byla brána součástí Donate CZ, od verze 1.0.8 je samostatný plugin.

## Instalace

- **Doporučeno:** v administraci WordPressu otevřete **Donate CZ → Nastavení → Platby → Add-ony** a klikněte na **Nainstalovat a aktivovat**. Donate CZ stáhne nejnovější vydání z tohoto repozitáře a před instalací ověří jeho podpis.
- **Ručně:** stáhněte `donate-cz-pays-X.Y.Z.zip` z [vydání na GitHubu](https://github.com/novlib/donate-cz-pays/releases) a nahrajte ho v Pluginy → Instalace pluginů → Nahrát plugin.
- Potřebuje **Donate CZ 1.0.8 nebo novější**, WordPress 6.4+ a PHP 8.1+.
- Klíče a nastavení brány zůstávají v Donate CZ (**Nastavení → Platby**). Při přechodu z Donate CZ 1.0.7 se nic nenastavuje znovu.
- Aktualizace nabízí WordPress v Nástěnka → Aktualizace. Balíček se před instalací ověřuje stejným klíčem jako Donate CZ.

## Nastavení brány

Platba kartou a bankovním převodem přes **Pays** (pays.cz). Způsob platby si dárce vybere na stránce Pays.

## 1. Údaje

1. Po podpisu smlouvy dostanete **ID obchodníka** (Merchant) a **ID obchodu** (Shop). **Heslo pro API** najdete v administraci Pays v **Nastavení → Komunikační adresy**.
2. Vložte je do **Donate CZ → Nastavení → Platby → Pays**, nebo je nastavte konstantami `DCZ_PAYS_TEST_MERCHANT`, `DCZ_PAYS_TEST_SHOP`, `DCZ_PAYS_TEST_API_PASSWORD` (a `…_LIVE_…`).
3. Pays vyžaduje, abyste jejím administrátorům poslali tři **komunikační adresy**. Plugin je zobrazuje na stránce brány (tlačítko Kopírovat):
   - úspěšná platba a chybná platba: `https://vas-web.cz/wp-json/donate-cz/v1/return/pays`;
   - potvrzení na pozadí: `https://vas-web.cz/wp-json/donate-cz/v1/webhook/pays`.
4. Pays nemá samostatné testovací prostředí. Pro testovací režim použijte svůj obchod s testovací platební metodou, kterou Pays zpřístupní po registraci.

## 2. Jak to funguje

- Jediný důvěryhodný zdroj je **potvrzení na pozadí**, podepsané HMAC-MD5 heslem pro API. Plugin podpis ověří, zkontroluje částku a měnu a odpoví HTTP 200 (Pays bere 202 i 200). Návrat dárce na web je jen informativní.
- Pays nemá API pro dotaz na stav ani pro refundace. **Platbu vracejte v administraci Pays.** Plugin to správci při pokusu o refundaci oznámí.
- Stav 1 („čeká se na potvrzení offline platby“) ponechá dar čekající. Dar, který se do nastavené doby (výchozí 24 h) nezaplatí, se označí jako opuštěný; pozdější potvrzení se přesto zapíše jako zaplacení.
- **Měsíční dar** funguje v režimu připomínky (viz níže): Pays opakované platby nenabízí.

## Vývoj

Testy běží nad testovací podporou Donate CZ bez WordPressu. Vedle tohoto repozitáře musí být klon Donate CZ s nainstalovanými vývojovými závislostmi (`../Donate-cz`, nebo cesta v proměnné `DCZ_CORE_DIR`):

```
php ../Donate-cz/vendor/bin/phpunit
php ../Donate-cz/vendor/bin/phpcs
php bin/i18n.php missing
php bin/i18n.php compile
```

CI (`ci.yml`) testuje add-on proti větvi `main` Donate CZ a nejdřív ověří, že jádro má aspoň verzi 1.0.8 (API pro add-ony bran). Před sloučením nového vydání jádra do `main` jde workflow spustit ručně (Actions → CI → Run workflow) s volbou `core-ref`, například s větví vydání jádra. Vydání (`release.yml`) se testuje a podepisuje vždy proti `main`.

Vydání: zvyšte `Version:` v `donate-cz-pays.php` a `DCZ_PAYS_VERSION`, doplňte `CHANGELOG.md` a pushněte tag `vX.Y.Z`. Workflow `release.yml` balíček otestuje, sestaví, podepíše klíčem z prostředí `release` (tajemství `DCZ_SIGNING_SECRET_KEY`, stejné jako u Donate CZ) a vytvoří vydání se soubory `donate-cz-pays-X.Y.Z.zip`, `.zip.sha256` a `.zip.sig`.

## Licence

GPL-2.0-or-later, viz `LICENSE`.
