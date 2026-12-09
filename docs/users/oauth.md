---
title: "Serveur OAuth2/OIDC"
weight: 35
description: "Configuration et utilisation du serveur OAuth2/OIDC intégré à SmartAuth pour le SSO et l'authentification machine-à-machine."
---

# Serveur OAuth2/OIDC

SmartAuth intègre un serveur OAuth2 compatible OpenID Connect. Il permet d'utiliser Dolibarr comme fournisseur d'identité (Identity Provider) central pour le Single Sign-On (SSO) avec des applications tierces.

## Activation

1. Allez dans **Accueil > Configuration > Modules > SmartAuth**
2. Ouvrez l'onglet **Serveur OAuth**
3. Cochez **Activer le serveur OAuth/OIDC**
4. Cliquez sur **Enregistrer**

![Page de configuration du serveur OAuth2/OIDC dans SmartAuth](screenshots/configuration-oauth.webp)

## Paramètres du serveur

### URL de l'issuer

L'URL de l'issuer identifie votre serveur OAuth. Si vous laissez ce champ vide, SmartAuth utilise l'URL auto-détectée de votre installation Dolibarr.

### Durées des jetons

| Paramètre | Description | Valeur par défaut |
|-----------|-------------|-------------------|
| Durée access token | Durée de validité d'un access token OAuth, en secondes | 3600 (1 heure) |
| Durée refresh token | Durée de validité d'un refresh token OAuth, en secondes | 2592000 (30 jours) |
| Durée code d'autorisation | Durée de validité d'un code d'autorisation, en secondes | 600 (10 minutes) |

### Sécurité

| Paramètre | Description |
|-----------|-------------|
| PKCE obligatoire pour clients publics | Recommandé pour les applications mobiles et les Single Page Applications (SPA). Activé par défaut. |
| Mémoriser les consentements | Évite de redemander le consentement à chaque connexion pour un même utilisateur et un même client. |
| Réduire les scopes demandés | Désactivé par défaut : une demande plus large que l'allowlist du client est refusée. Activé : les scopes hors allowlist sont ignorés et l'intersection est accordée (RFC 6749 3.3). |

## Endpoints OIDC

Lorsque le serveur OAuth est activé, les endpoints suivants sont disponibles :

| Endpoint | URL |
|----------|-----|
| Discovery | `/.well-known/openid-configuration` |
| Discovery (RFC 8414) | `/.well-known/oauth-authorization-server` |
| JWKS | `/.well-known/jwks.json` |
| Authorization | `/oauth/authorize` |
| Token | `/oauth/token` |
| Userinfo | `/oauth/userinfo` |
| Revocation | `/oauth/revoke` |
| End Session | `/oauth/logout` |

Ces URLs sont affichées directement dans l'onglet de configuration du serveur OAuth après activation.

## API interne : autoriser un client

Les routes que les modules de l'instance exposent en `oauth2` (l'API interne,
dite first-party) sont **fermées par défaut**. Sans cela, n'importe quel client
OAuth de l'instance pourrait appeler n'importe quelle route de n'importe quel
module avec les droits de son utilisateur de service.

La fiche d'un client OAuth affiche donc son état et porte les deux boutons
correspondants :

| État | Ce qu'il signifie |
|------|-------------------|
| Autorisé | Le client peut appeler les routes `oauth2` des modules de l'instance |
| Non autorisé | Le client obtient bien un jeton, mais chaque appel répond 401 |

C'est le symptôme à connaître : les identifiants sont bons, le jeton est délivré,
la route est trouvée, et l'appel est refusé quand même. Le journal Dolibarr le
nomme : `SMARTAUTH_API_AUDIENCE not set - refusing <client_id>`.

Les boutons écrivent la constante `SMARTAUTH_API_AUDIENCE`, qui est une liste :
autoriser un client ne touche pas les autres, et le retirer non plus. Le retrait
demande une confirmation, les appels du produit concerné s'arrêtant aussitôt.

## Portail SSO public

SmartAuth fournit un portail web public (`htdocs/custom/smartauth/public/`) destiné à être exposé sur un sous-domaine dédié (par exemple `https://auth.exemple.fr`). Ce portail sert :

| URL | Rôle |
|-----|------|
| `/` | Page d'accueil de marque avec 3 cartes (Se connecter, Créer un compte, Mon compte) |
| `/login` | Formulaire de connexion (utilisé par les flux OAuth2 et en accès direct) |
| `/register` | Formulaire d'inscription (si activé) : adresse e-mail et nom, sans mot de passe |
| `/register/confirm` | Lien reçu par email : la personne choisit son mot de passe, ce qui active le compte |
| `/account` | Page de gestion du compte utilisateur (post-connexion) |
| `/forgot-password` | Formulaire de demande de réinitialisation du mot de passe |
| `/reset-password` | Formulaire de nouveau mot de passe (lien reçu par email) |
| `/oauth/*` | Endpoints OAuth2 (authorize, token, userinfo, revoke, logout) |
| `/.well-known/*` | Discovery OIDC + JWKS |

Tous les visuels (CSS, logo, polices) sont chargés en same-origin depuis `/assets/`.

### Configuration du vhost Apache

Créez un vhost dédié pointant sur `htdocs/custom/smartauth/public/` comme `DocumentRoot`. Exemple minimal :

```apache
<VirtualHost *:443>
    ServerName auth.exemple.fr
    DocumentRoot /var/www/dolibarr/htdocs/custom/smartauth/public

    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/auth.exemple.fr/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/auth.exemple.fr/privkey.pem

    <Directory /var/www/dolibarr/htdocs/custom/smartauth/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # RFC 8615 reserves /.well-known/ for service discovery (OIDC, ACME...).
    # La config Apache par défaut sur Debian/Ubuntu interdit globalement
    # les chemins commençant par un point ; cette exception est obligatoire
    # pour que les endpoints de discovery OIDC soient accessibles.
    <LocationMatch "^/\.well-known/">
        Require all granted
    </LocationMatch>

    ErrorLog  ${APACHE_LOG_DIR}/auth.exemple.fr-error.log
    CustomLog ${APACHE_LOG_DIR}/auth.exemple.fr-access.log combined
</VirtualHost>
```

Validez la configuration et rechargez Apache :

```bash
sudo apache2ctl configtest
sudo systemctl reload apache2
```

> **À retenir** : `AllowOverride All` est nécessaire pour que le `.htaccess` fourni par le module (`public/.htaccess`) soit pris en compte (réécritures vers `index.php`, headers de sécurité, MIME types des assets).

### Résoudre "Forbidden" sur /.well-known/

Si la requête `https://auth.exemple.fr/.well-known/openid-configuration` répond **403 Forbidden**, c'est que la règle globale Apache `<DirectoryMatch "(^|/)\.">` (commune sur Debian/Ubuntu) bloque le chemin avant même que le `.htaccess` du module ne s'exécute. Le `<LocationMatch>` indiqué plus haut résout le problème en autorisant explicitement `/.well-known/`.

Diagnostic sur le serveur :

```bash
# Repérer la règle qui bloque
sudo grep -rni "well-known\|directorymatch" /etc/apache2/ | head

# Confirmer dans le journal d'erreurs
sudo tail -30 /var/log/apache2/error.log | grep -i "denied\|forbid\|well-known"
```

Test après application du fix :

```bash
curl -i https://auth.exemple.fr/.well-known/openid-configuration
```

Doit renvoyer `HTTP/1.1 200` et un corps JSON contenant `"issuer"`, `"authorization_endpoint"`, etc.

### Constante SMARTAUTH_APP_URL

Le lien envoyé par email pour réinitialiser un mot de passe pointe par défaut sur `DOL_MAIN_URL_ROOT` (l'URL principale de Dolibarr). Pour que ce lien arrive sur le portail SSO et non sur l'admin Dolibarr, définissez la constante `SMARTAUTH_APP_URL` :

1. Allez dans **Accueil > Configuration > Divers**
2. Ajoutez/modifiez la constante `SMARTAUTH_APP_URL` avec pour valeur l'URL racine du portail (exemple : `https://auth.exemple.fr`)
3. Enregistrez

Le mail de réinitialisation contiendra alors un lien `https://auth.exemple.fr/reset-password?token=...&email=...` qui ouvre directement le formulaire sur le portail SSO.

### Activation / désactivation des parcours self-service

Deux constantes Dolibarr contrôlent l'affichage des cartes "Créer un compte" et "Mon compte" sur la page d'accueil du portail :

| Constante | Valeur par défaut | Effet |
|-----------|-------------------|-------|
| `SMARTAUTH_REGISTRATION_ENABLED` | 1 | La carte "Créer un compte" est affichée et la route `/register` est accessible |
| `SMARTAUTH_ACCOUNT_ENABLED` | 1 | La carte "Mon compte" est affichée et la route `/account` est accessible |

Définissez-les à 0 pour masquer les parcours correspondants si votre déploiement ne les autorise pas (exemple : inscriptions réservées à un workflow externe).

## Gestion des clients OAuth

### Créer un client

1. Depuis l'onglet **Serveur OAuth**, cliquez sur **Clients OAuth** ou accédez directement à la liste des clients
2. Cliquez sur **Nouveau client**
3. Renseignez les informations du client :

![Formulaire de création d'un client OAuth avec les champs principaux](screenshots/creation-client-oauth.webp)

| Champ | Description |
|-------|-------------|
| Nom | Nom du client (exemple : "Mon application WordPress") |
| URIs de redirection | Une URI par ligne. Doit être une URL valide en HTTPS. |
| Scopes autorisés | Scopes que le client peut demander (openid, profile, email, groups, roles, offline_access, dolibarr_api) |
| Grant types autorisés | Types d'autorisation : Authorization Code (apps web), Refresh Token, Client Credentials (machine-à-machine) |
| Type de client | Confidentiel (application serveur avec secret) ou Public (application mobile/SPA avec PKCE) |
| PKCE obligatoire | Recommandé pour tous les clients |

### Scopes disponibles

| Scope | Description |
|-------|-------------|
| `openid` | Requis pour OpenID Connect |
| `profile` | Profil utilisateur (nom, etc.) |
| `email` | Adresse email |
| `groups` | Groupes utilisateur |
| `offline_access` | Accès hors ligne (refresh token) |
| `roles` | Rôles déduits des permissions Dolibarr |
| `dolibarr_api` | Clef API Dolibarr de l'utilisateur, exposée via le claim `dolibarr_api_key` |

Des scopes personnalisés peuvent être enregistrés par les modules externes.

### Exigences et valeurs par défaut des scopes

Conformément à RFC 6749 sections 3.3 et 3.4 :

- Le paramètre `scope` est **requis** sur `/oauth/authorize`. Une demande
  sans scope, ou avec un scope vide, est refusée avec l'erreur `invalid_scope` :
  il n'y a pas de scope par défaut sur le flux par code d'autorisation.
- Un scope demandé qui ne figure pas dans l'allowlist du client : par défaut
  (option **Réduire les scopes demandés** désactivée), la demande est
  refusée avec `invalid_scope`, et le `error_description` liste les scopes
  disponibles pour ce client. Avec l'option activée (onglet Serveur OAuth),
  les scopes hors allowlist sont **ignorés** (RFC 6749 3.3) : le
  consentement et le jeton ne portent que l'intersection des scopes
  demandés et autorisés ; si aucun scope demandé n'est autorisé, la demande
  échoue avec `invalid_scope`.
- La réponse du token endpoint contient toujours le paramètre `scope` avec
  les scopes réellement accordés (RFC 6749 3.4) : c'est ainsi qu'un client
  dont la demande a été réduite apprend les scopes effectifs.
- Sur le grant `refresh_token`, sans paramètre `scope`, le nouveau jeton
  conserve les scopes du jeton d'origine ; une réduction via `scope` est
  acceptée, une extension est refusée avec `invalid_scope`.
- Sur le grant `client_credentials`, sans paramètre `scope`, tous les
  scopes autorisés du client sont accordés, et annoncés dans le `scope`
  de la réponse.

### Client confidentiel ou public

- **Client confidentiel** -- Application serveur capable de protéger un secret (exemple : backend WordPress, Nextcloud). Un secret est généré et affiché une seule fois lors de la création.
- **Client public (PKCE)** -- Application mobile ou SPA qui ne peut pas stocker un secret en toute sécurité. L'authentification utilise PKCE (Proof Key for Code Exchange) à la place.

> **Attention** : Le secret client est affiché une seule fois lors de la création. Copiez-le et conservez-le dans un endroit sécurisé. Il ne peut pas être récupéré ultérieurement. Vous pouvez toutefois le régénérer si nécessaire.

### Gérer un client existant

Depuis la liste des clients OAuth, vous pouvez :

- **Consulter** -- Voir les détails du client, ses jetons actifs et le dernier jeton émis
- **Modifier** -- Mettre à jour les URIs de redirection, les scopes et les grants autorisés
- **Activer/Désactiver** -- Activer ou désactiver temporairement un client
- **Régénérer le secret** -- Générer un nouveau secret (l'ancien est immédiatement invalidé)
- **Supprimer** -- Supprimer le client et révoquer tous ses jetons

## Client Credentials (machine-à-machine)

Le grant type `client_credentials` permet l'authentification entre serveurs sans interaction utilisateur.

### Configuration

1. Créez un client OAuth de type **confidentiel**
2. Activez le grant type **Client Credentials**
3. Définissez un **utilisateur de service** sur la fiche du client

L'utilisateur de service détermine les permissions et l'entité pour les opérations effectuées par le client. Si aucun utilisateur de service n'est défini sur le client, SmartAuth utilise l'utilisateur par défaut global (constante SMARTAUTH_DEFAULT_USER).

### Fonctionnement

1. Le client envoie `grant_type=client_credentials` avec son `client_id` et `client_secret`
2. SmartAuth valide les identifiants et les scopes demandés
3. SmartAuth retourne un `access_token` JWT (pas de refresh token ni d'id_token en mode client credentials)

## Intégration Dolibarr (SSO)

SmartAuth peut servir de fournisseur d'authentification pour une autre instance Dolibarr.

### Création du client Dolibarr

1. Allez dans l'onglet **Serveur OAuth**
2. Dans la section **Intégration Dolibarr**, cliquez sur **Créer le client Dolibarr**
3. Indiquez l'URI de redirection de votre instance Dolibarr cible, sous la forme
   `https://votre-dolibarr/index.php?afteroauthloginreturn=1` : c'est le
   paramètre `afteroauthloginreturn` qui fait traiter le retour du SSO par
   Dolibarr. À la réactivation du module, cette variante est ajoutée
   automatiquement à côté de chaque URI `.../index.php` déjà enregistrée sur le
   client `dolibarr-erp`.

### Configuration de l'instance Dolibarr cible

Après la création du client, l'onglet affiche les instructions de configuration :

1. Si SmartAuth n'est pas activé sur l'instance cible, copiez-y le fichier
   d'authentification (s'il l'est, Dolibarr le trouve dans le module) :

    ```bash
    cp htdocs/custom/smartauth/core/login/functions_smartauthoauth.php \
       /chemin/vers/dolibarr/htdocs/core/login/
    ```

2. Modifiez le fichier `conf.php` de l'instance cible :

    ```php
    $dolibarr_main_authentication = 'smartauthoauth,dolibarr';
    ```

3. Configurez les constantes Dolibarr sur l'instance cible :

    | Constante | Valeur |
    |-----------|--------|
    | `SMARTAUTH_OAUTH_ISSUER` | URL de votre serveur SmartAuth |
    | `SMARTAUTH_OAUTH_CLIENT_ID` | `dolibarr-erp` |

### Test de connexion

Depuis l'onglet **Serveur OAuth**, utilisez le bouton **Tester la connexion** pour vérifier que le serveur SmartAuth est accessible via l'endpoint de discovery.
