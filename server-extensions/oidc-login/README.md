# OpenID Connect login

Sign in to the ezXSS panel with Microsoft Entra ID, Google, Keycloak or any other OpenID Connect provider. Each enabled provider gets a **Sign in with ...** button on the login screen, and password login can be turned off.

Uses the authorization code flow with PKCE. The id_token signature is checked against the provider's published keys, along with `iss`, `aud`, `azp`, `exp`, `nbf` and `nonce`.

## Install

Copy this folder to `extensions/oidc-login/` in your ezXSS install root, then add the providers to `.env`.

The redirect URI to register at every provider is `https://your-ezxss-domain/sso/{provider}/callback`, for example `/sso/microsoft/callback`.

## Configuration

```
OIDC_PROVIDERS=microsoft,google,keycloak
OIDC_ONLY=false
```

`OIDC_PROVIDERS` lists the enabled provider ids. `OIDC_ONLY=true` hides the password form and blocks `/api/auth/login`, `/api/auth/twofa` and `/api/register`. Remove the extension folder to get password login back if your provider is unavailable.

Every provider reads `OIDC_{ID}_*` keys:

| Key | Description |
|-----|-------------|
| `CLIENT_ID` | Client ID. A provider without one is skipped. |
| `CLIENT_SECRET` | Client secret. |
| `ISSUER` | Issuer URL, the part before `/.well-known/openid-configuration`. |
| `LABEL` | Button text after "Sign in with". |
| `USERNAME_CLAIM` | Claim matched against the ezXSS username, lowercased. |
| `AUTO_CREATE` | `true` creates an ezXSS account on first sign-in. Otherwise only existing accounts can sign in. |
| `DEFAULT_ROLE` | Role for created accounts, default `user`. |
| `ROLES_CLAIM` | Claim holding the user's roles at the provider, dot paths allowed. |
| `ROLE_MAP` | Provider role to ezXSS role for created accounts, for example `ezxss-admin=admin,ezxss-tester=tester`. |
| `DOMAINS` | Comma-separated email domains allowed to sign in. Requires an email-style username. |

Usernames are often email addresses. Pair the extension with [`email-usernames.php`](../email-usernames.php) so those names also work in the panel forms.

The ezXSS two-factor code is not asked for provider sign-ins. Enforce MFA at the provider.

## Microsoft Entra ID

Register an app under **App registrations** with account type **this organizational directory only**, a **Web** redirect URI and a client secret. Optionally add app roles, such as `ezXSS.Admin`, and assign them to users or groups.

```
OIDC_MICROSOFT_TENANT=your-tenant-id
OIDC_MICROSOFT_CLIENT_ID=application-client-id
OIDC_MICROSOFT_CLIENT_SECRET=client-secret-value
OIDC_MICROSOFT_ROLE_MAP=ezXSS.Admin=admin
```

Defaults: issuer built from `TENANT`, username `preferred_username` (the UPN), roles from `roles`. Multi-tenant values such as `common` fail the issuer check.

## Google

Create an OAuth client of type **Web application** in the Google Cloud console.

```
OIDC_GOOGLE_CLIENT_ID=...apps.googleusercontent.com
OIDC_GOOGLE_CLIENT_SECRET=...
OIDC_GOOGLE_DOMAINS=yourcompany.com
```

Defaults: username `email`, which must be verified. Anyone can own a Google account, so with `DOMAINS` set the Workspace `hd` claim must match as well, and `AUTO_CREATE` is refused without `DOMAINS`.

## Keycloak

Create a confidential OpenID Connect client with the redirect URI. To map roles, add a **User Realm Role** mapper with claim name `realm_access.roles` and **Add to ID token** on.

```
OIDC_KEYCLOAK_ISSUER=https://keycloak.example.com/realms/yourrealm
OIDC_KEYCLOAK_CLIENT_ID=ezxss
OIDC_KEYCLOAK_CLIENT_SECRET=...
OIDC_KEYCLOAK_ROLE_MAP=ezxss-admin=admin
```

Defaults: username `preferred_username`, roles from `realm_access.roles`.

## Other providers

Any other id is a generic provider and needs at least `ISSUER` and `CLIENT_ID`:

```
OIDC_PROVIDERS=authentik
OIDC_AUTHENTIK_ISSUER=https://auth.example.com/application/o/ezxss
OIDC_AUTHENTIK_CLIENT_ID=...
OIDC_AUTHENTIK_CLIENT_SECRET=...
OIDC_AUTHENTIK_USERNAME_CLAIM=email
```

## Behind a proxy

The redirect URI is built from the request host. Set `OIDC_REDIRECT_BASE=https://your-ezxss-domain` when a proxy changes the host or scheme, or set `TRUST_PROXY=true` so `X-Forwarded-Proto` is read.

## Testing without an account

[mock-oauth2-server](https://github.com/navikt/mock-oauth2-server) runs any number of issuers and shows a login form where you type the claims yourself:

```
docker run -p 8080:8080 ghcr.io/navikt/mock-oauth2-server
```

```
OIDC_PROVIDERS=microsoft
OIDC_MICROSOFT_ISSUER=http://localhost:8080/microsoft
OIDC_MICROSOFT_CLIENT_ID=ezxss-test
OIDC_MICROSOFT_CLIENT_SECRET=anything
```

On sign-in, enter claims such as `{"preferred_username": "admin@example.com", "roles": ["ezXSS.Admin"]}`. The ezXSS server and the browser must reach the issuer at the same URL, because the issuer is taken from the request host.
