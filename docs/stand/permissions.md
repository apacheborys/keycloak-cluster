# Permissions the bridge needs

Users, the bridge's client and the trusted issuer live in the `demo` realm, never in `master` (ADR 0009). The
client's service account holds only these roles of the realm's `realm-management` client:

| Role | Needed for |
|---|---|
| `manage-users` | users and their realm roles |
| `manage-clients` | client scopes and protocol mappers (the identifier claim) |
| `manage-realm` | user profile, realm roles, the realm's default client scopes |

Each `manage-*` role includes the matching view and query rights. Nothing else is needed: neither `admin`
nor `realm-admin`, and no role in `master`. TASK-025 checked the list by removing one role at a time on a
fresh realm. Use the same list for your own client.

On Keycloak 26.8 and later the client also needs the built-in client scope `kc-admin-api` as a default scope: it
puts the Admin API's audience into the token, and without it every Admin API call gets 401. Bootstrap adds it when
the realm has that scope.
