# Changelog

## Unreleased

### Bugs

- Mozart-Build verarbeitet gültige zyklische Composer-Abhängigkeiten vollständig und deterministisch statt rekursiv abzubrechen; die isolierte OIDC-Diagnose begrenzt den bekannten Upstream-Zyklus, ohne Build- oder Kollisionsprüfungen zu überspringen.

- Passkey-Anmeldung bestätigt die gespeicherte Core-Sitzung vor dem REST-Erfolg, erfasst neue Tokens vor regulären Cookie-Hooks und unterscheidet fehlgeschlagene Rollbacks ohne Tokenprotokollierung. (#36)
- Der Wechsel zum Passwort verwirft laufende Passkey-Versuche einschließlich Optionsabruf, Browser-Prompt und Verify-Antwort; verspätete Ergebnisse lösen weder Verify noch Weiterleitung aus. Bereits serverseitig angenommene Anmeldungen werden dadurch nicht zurückgenommen. (#37)
- Passkey-Anmeldung prüft das Peerlimit vor dem gemeinsamen Sitebudget. (#31)
- Umbenennen und Widerrufen verwenden die Credential-ID aus dem URL-Pfad. Die Profilverwaltung mit Passwort funktioniert auch ohne WebAuthn. (#32, #34)
- Fehlgeschlagene Lesezugriffe brechen Passkey-Liste, Registrierung und Datenschutzexport ab. Fehlgeschlagene Datenschutzlöschungen bleiben für einen erneuten Versuch offen. (#33, #38)
- Kompatibilitätsangabe nach den WordPress-7.2-Integrations- und Chromium-Tests auf 7.2 aktualisiert.

### Dependencies

- Sicherheitsupdate der isolierten OIDC-Testabhängigkeiten: `facile-it/php-jose-verifier` 1.0.2 und dessen erforderliche JWT-Abhängigkeiten 4.3.1 einschließlich API-Anpassung der Testfixtures; ausgelieferte Plugin-Abhängigkeiten und Diagnose-Gates unverändert.
