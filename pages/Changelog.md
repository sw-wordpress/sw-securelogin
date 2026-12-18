# Changelog

## Unreleased

### Bugs

- Passkey-Anmeldung prüft das Peerlimit vor dem gemeinsamen Sitebudget. (#31)
- Umbenennen und Widerrufen verwenden die Credential-ID aus dem URL-Pfad. Die Profilverwaltung mit Passwort funktioniert auch ohne WebAuthn. (#32, #34)
- Fehlgeschlagene Lesezugriffe brechen Passkey-Liste, Registrierung und Datenschutzexport ab. Fehlgeschlagene Datenschutzlöschungen bleiben für einen erneuten Versuch offen. (#33, #38)
