# Sync API - Documentation Frontend

Documentation technique pour l'implémentation du client de synchronisation offline.

## Vue d'ensemble

L'API Sync permet aux applications mobiles/web de fonctionner en mode offline avec synchronisation bidirectionnelle vers le serveur Dolibarr.

### Architecture

```
+-------------------+       +-------------------+       +-------------------+
|   Application     |       |    IndexedDB      |       |   Serveur API     |
|    Frontend       | <---> |  (Stockage local) | <---> |   SmartAuth       |
+-------------------+       +-------------------+       +-------------------+
```

### Flux de synchronisation

1. **Enregistrement** : Le client s'enregistre auprès du serveur
2. **Pull initial** : Récupération de toutes les données (premier sync)
3. **Travail offline** : Modifications stockées localement
4. **Push** : Envoi des modifications au serveur
5. **Résolution des conflits** : Gestion manuelle si nécessaire

---

## Authentification

Toutes les requêtes nécessitent un token JWT valide.

```http
Authorization: Bearer <access_token>
```

Le token est obtenu via l'endpoint `/auth/login` de SmartAuth.

---

## Endpoints

### POST /sync/register

Enregistre un nouveau client de synchronisation.

**Request:**

```json
{
    "client_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "app_version": "1.2.3",
    "sync_scope": ["thirdparty", "contact", "product"]
}
```

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `client_uuid` | string | Oui | UUID unique du client (généré côté client) |
| `app_version` | string | Non | Version de l'application |
| `sync_scope` | string[] | Non | Types d'objets à synchroniser (défaut: tous) |

**Response (200):**

```json
{
    "client_id": 123,
    "client_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "server_time": "2025-01-19T10:30:00+00:00",
    "sync_scope": {
        "thirdparty": true,
        "contact": true,
        "product": true
    }
}
```

---

### GET /sync/pull

Récupère les modifications depuis le serveur.

**Query Parameters:**

| Param | Type | Requis | Description |
|-------|------|--------|-------------|
| `client_uuid` | string | Oui | UUID du client |
| `object_type` | string | Oui | Type d'objet (thirdparty, contact, product) |
| `last_sync_at` | string | Non | Timestamp ISO du dernier sync (optionnel) |

**Request:**

```
GET /sync/pull?client_uuid=550e8400-e29b-41d4-a716-446655440000&object_type=thirdparty
```

**Response (200):**

```json
{
    "updated": [
        {
            "id": 1,
            "nom": "Entreprise A",
            "email": "contact@entreprise-a.fr",
            "tms": "2025-01-19T10:00:00+00:00"
        },
        {
            "id": 2,
            "nom": "Entreprise B",
            "email": "info@entreprise-b.fr",
            "tms": "2025-01-19T10:15:00+00:00"
        }
    ],
    "deleted": [
        {
            "id": 5,
            "deleted_at": "2025-01-19T09:00:00+00:00"
        }
    ],
    "server_time": "2025-01-19T10:30:00+00:00"
}
```

> **Important:** Le champ `tms` est le timestamp de dernière modification serveur. Il doit être conservé pour la détection des conflits lors du push.

---

### POST /sync/push

Envoie les modifications locales vers le serveur.

**Request:**

```json
{
    "client_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "object_type": "thirdparty",
    "changes": [
        {
            "action": "create",
            "temp_id": "local-123",
            "data": {
                "nom": "Nouvelle Entreprise",
                "email": "nouveau@example.fr"
            }
        },
        {
            "action": "update",
            "id": 1,
            "base_tms": "2025-01-19T10:00:00+00:00",
            "data": {
                "email": "updated@entreprise-a.fr"
            }
        },
        {
            "action": "delete",
            "id": 5,
            "base_tms": "2025-01-19T08:00:00+00:00"
        }
    ]
}
```

**Structure d'un changement:**

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `action` | string | Oui | `create`, `update`, ou `delete` |
| `id` | number | Oui* | ID serveur de l'objet (*sauf pour create) |
| `temp_id` | string | Non | ID temporaire local (pour create) |
| `base_tms` | string | Oui* | Timestamp de base pour détection conflit (*sauf create) |
| `data` | object | Oui* | Données de l'objet (*sauf delete) |

**Response (200):**

```json
{
    "success": [1, 2],
    "conflicts": [
        {
            "object_id": 3,
            "client_tms": "2025-01-19T09:00:00+00:00",
            "server_tms": "2025-01-19T09:30:00+00:00",
            "field_conflicts": {
                "email": {
                    "client": "client@example.fr",
                    "server": "server@example.fr"
                }
            }
        }
    ],
    "errors": [
        {
            "id": 4,
            "error": "Validation failed: email format invalid"
        }
    ],
    "id_mapping": {
        "local-123": 456
    },
    "server_time": "2025-01-19T10:30:00+00:00"
}
```

| Champ | Description |
|-------|-------------|
| `success` | IDs des objets synchronisés avec succès |
| `conflicts` | Liste des conflits détectés (résolution manuelle requise) |
| `errors` | Liste des erreurs (validation, permissions, etc.) |
| `id_mapping` | Mapping temp_id -> server_id pour les créations |
| `ignored_fields` | Présent seulement s'il n'est pas vide. Une entrée `{temp_id?, id, fields}` par création ou modification appliquée sans certaines de ses clés (champ non autorisé en écriture, lien vers un objet d'une autre entité). Le client doit recharger l'objet : ces valeurs ne sont pas enregistrées |

Une création rejouée alors que la première est encore en cours (même `temp_id`,
deux envois simultanés) revient dans `errors` avec `"Create already in
progress"` : l'objet n'est créé qu'une fois, le client renvoie la création
plus tard et reçoit alors l'identifiant d'origine.

Une suppression accompagnée d'un `base_tms` antérieur à la dernière modification
de l'objet n'est pas appliquée : elle revient dans `conflicts` avec
`"action": "delete"` et `field_conflicts` vide, sans ligne de conflit côté
serveur. Le client recharge l'objet avant de redemander la suppression.

---

### GET /sync/status

Obtient le statut de synchronisation du client.

**Request:**

```
GET /sync/status?client_uuid=550e8400-e29b-41d4-a716-446655440000
```

**Response (200):**

```json
{
    "client_uuid": "550e8400-e29b-41d4-a716-446655440000",
    "last_sync_at": "2025-01-19T10:00:00+00:00",
    "pending_conflicts": 2,
    "server_time": "2025-01-19T10:30:00+00:00",
    "sync_scope": {
        "thirdparty": true,
        "contact": true,
        "product": true
    }
}
```

---

### GET /sync/conflicts

Liste les conflits en attente de résolution.

`object_type` est le type de la façade (`thirdparty`, `invoice`...) auquel le
conflit appartient : c'est lui qu'il faut utiliser, et non `table_name`, car
plusieurs types peuvent partager une même table Dolibarr (un type enregistré
par un module à côté d'un type intégré). Il vaut `null` dans un seul cas : un
conflit enregistré par une version antérieure sur une table que partagent
plusieurs types. `table_name` reste renvoyé pour les clients existants.

**Request:**

```
GET /sync/conflicts?client_uuid=550e8400-e29b-41d4-a716-446655440000
```

**Response (200):**

```json
{
    "conflicts": [
        {
            "id": 1,
            "object_type": "thirdparty",
            "table_name": "societe",
            "object_id": 123,
            "client_data": {
                "nom": "Client Version",
                "email": "client@example.fr"
            },
            "server_data": {
                "nom": "Server Version",
                "email": "server@example.fr"
            },
            "client_tms": "2025-01-19T09:00:00+00:00",
            "server_tms": "2025-01-19T09:30:00+00:00",
            "field_conflicts": {
                "nom": {
                    "client": "Client Version",
                    "server": "Server Version"
                },
                "email": {
                    "client": "client@example.fr",
                    "server": "server@example.fr"
                }
            },
            "date_creation": "2025-01-19T10:00:00+00:00"
        }
    ],
    "server_time": "2025-01-19T10:30:00+00:00"
}
```

---

### POST /sync/conflicts/{id}/resolve

Résout un conflit de synchronisation.

**Request:**

```json
{
    "resolution": "merged",
    "data": {
        "nom": "Nom Final Choisi",
        "email": "final@example.fr"
    }
}
```

| Champ | Type | Requis | Description |
|-------|------|--------|-------------|
| `resolution` | string | Oui | `client`, `server`, ou `merged` |
| `data` | object | Non* | Données finales (*requis si resolution=merged) |

**Stratégies de résolution:**

| Strategy | Description |
|----------|-------------|
| `client` | Garder la version client (écrase le serveur) |
| `server` | Garder la version serveur (abandonne les modifications client) |
| `merged` | Fusion manuelle (nécessite le champ `data`) |

**Response (200):**

```json
{
    "success": true,
    "message": "Conflict resolved successfully"
}
```

---

## Types d'objets synchronisables

### Phase 1 (MVP)

| Type | Table Dolibarr | Description |
|------|----------------|-------------|
| `thirdparty` | `llx_societe` | Tiers (clients, fournisseurs) |
| `contact` | `llx_socpeople` | Contacts |
| `product` | `llx_product` | Produits et services |

### Priorité de synchronisation

Les objets ont une priorité de sync qui détermine l'ordre de traitement:

- **high**: thirdparty, contact (synchronisés en premier)
- **medium**: product
- **low**: dictionnaires (readonly)

---

## Schéma IndexedDB recommandé

```javascript
const dbSchema = {
    version: 1,
    stores: {
        // Stockage des objets synchronisés
        thirdparties: {
            keyPath: 'id',
            indexes: {
                tms: 'tms',
                sync_status: 'sync_status'
            }
        },
        contacts: {
            keyPath: 'id',
            indexes: {
                tms: 'tms',
                fk_soc: 'fk_soc',
                sync_status: 'sync_status'
            }
        },
        products: {
            keyPath: 'id',
            indexes: {
                tms: 'tms',
                sync_status: 'sync_status'
            }
        },

        // File d'attente des modifications locales
        sync_queue: {
            keyPath: 'local_id',
            autoIncrement: true,
            indexes: {
                object_type: 'object_type',
                action: 'action',
                created_at: 'created_at'
            }
        },

        // Métadonnées de synchronisation
        sync_meta: {
            keyPath: 'key'
        }
    }
};
```

### Structure sync_queue

```javascript
{
    local_id: 1,              // Auto-increment
    object_type: 'thirdparty',
    action: 'update',         // create, update, delete
    object_id: 123,           // ID serveur (null pour create)
    temp_id: 'local-abc',     // ID temporaire (pour create)
    base_tms: '2025-01-19T10:00:00+00:00',
    data: { /* modifications */ },
    created_at: '2025-01-19T10:30:00+00:00',
    retry_count: 0
}
```

### Structure sync_meta

```javascript
// Dernier timestamp de sync par type
{ key: 'last_sync_thirdparty', value: '2025-01-19T10:00:00+00:00' }
{ key: 'last_sync_contact', value: '2025-01-19T10:00:00+00:00' }

// UUID client
{ key: 'client_uuid', value: '550e8400-e29b-41d4-a716-446655440000' }
```

---

## Implémentation du client

### Classe SyncManager (exemple)

```javascript
class SyncManager {
    constructor(apiBaseUrl, authToken) {
        this.apiBaseUrl = apiBaseUrl;
        this.authToken = authToken;
        this.clientUUID = null;
        this.db = null;
    }

    async init() {
        // Ouvrir IndexedDB
        this.db = await this.openDatabase();

        // Récupérer ou générer client_uuid
        let meta = await this.db.get('sync_meta', 'client_uuid');
        if (!meta) {
            this.clientUUID = crypto.randomUUID();
            await this.db.put('sync_meta', {
                key: 'client_uuid',
                value: this.clientUUID
            });
        } else {
            this.clientUUID = meta.value;
        }
    }

    async register(appVersion) {
        const response = await this.apiCall('POST', '/sync/register', {
            client_uuid: this.clientUUID,
            app_version: appVersion
        });
        return response;
    }

    async pull(objectType) {
        // Récupérer le dernier timestamp de sync
        const lastSyncKey = `last_sync_${objectType}`;
        const meta = await this.db.get('sync_meta', lastSyncKey);
        const lastSyncAt = meta?.value || null;

        const response = await this.apiCall('GET', '/sync/pull', {
            client_uuid: this.clientUUID,
            object_type: objectType,
            last_sync_at: lastSyncAt
        });

        // Appliquer les mises à jour
        for (const item of response.updated) {
            await this.db.put(this.getStoreName(objectType), {
                ...item,
                sync_status: 'synced'
            });
        }

        // Supprimer les objets marqués comme supprimés
        for (const deleted of response.deleted) {
            await this.db.delete(this.getStoreName(objectType), deleted.id);
        }

        // Mettre à jour le timestamp
        await this.db.put('sync_meta', {
            key: lastSyncKey,
            value: response.server_time
        });

        return response;
    }

    async push(objectType) {
        // Récupérer les modifications en attente
        const queue = await this.db.getAllFromIndex(
            'sync_queue',
            'object_type',
            objectType
        );

        if (queue.length === 0) return { success: [] };

        // Préparer les changements
        const changes = queue.map(item => ({
            action: item.action,
            id: item.object_id,
            temp_id: item.temp_id,
            base_tms: item.base_tms,
            data: item.data
        }));

        const response = await this.apiCall('POST', '/sync/push', {
            client_uuid: this.clientUUID,
            object_type: objectType,
            changes: changes
        });

        // Traiter les succès
        for (const localItem of queue) {
            const isSuccess = response.success.includes(localItem.object_id) ||
                (localItem.temp_id && response.id_mapping[localItem.temp_id]);

            if (isSuccess) {
                // Supprimer de la queue
                await this.db.delete('sync_queue', localItem.local_id);

                // Mettre à jour l'ID si création
                if (localItem.temp_id && response.id_mapping[localItem.temp_id]) {
                    const newId = response.id_mapping[localItem.temp_id];
                    const storeName = this.getStoreName(objectType);
                    const obj = await this.db.get(storeName, localItem.temp_id);
                    if (obj) {
                        await this.db.delete(storeName, localItem.temp_id);
                        obj.id = newId;
                        obj.sync_status = 'synced';
                        await this.db.put(storeName, obj);
                    }
                }
            }
        }

        return response;
    }

    // Ajouter une modification à la queue
    async queueChange(objectType, action, objectId, data, baseTms = null) {
        const tempId = action === 'create' ? `local-${Date.now()}` : null;

        await this.db.add('sync_queue', {
            object_type: objectType,
            action: action,
            object_id: objectId,
            temp_id: tempId,
            base_tms: baseTms,
            data: data,
            created_at: new Date().toISOString(),
            retry_count: 0
        });

        return tempId;
    }

    async getConflicts() {
        return this.apiCall('GET', '/sync/conflicts', {
            client_uuid: this.clientUUID
        });
    }

    async resolveConflict(conflictId, resolution, data = null) {
        const body = { resolution };
        if (data) body.data = data;

        return this.apiCall('POST', `/sync/conflicts/${conflictId}/resolve`, body);
    }

    // Synchronisation complète
    async fullSync() {
        const objectTypes = ['thirdparty', 'contact', 'product'];
        const results = { pulls: {}, pushes: {}, errors: [] };

        for (const type of objectTypes) {
            try {
                // Push d'abord
                results.pushes[type] = await this.push(type);
                // Puis pull
                results.pulls[type] = await this.pull(type);
            } catch (error) {
                results.errors.push({ type, error: error.message });
            }
        }

        return results;
    }

    // Helper: appel API
    async apiCall(method, endpoint, params = {}) {
        const url = new URL(this.apiBaseUrl + endpoint);
        const options = {
            method: method,
            headers: {
                'Authorization': `Bearer ${this.authToken}`,
                'Content-Type': 'application/json'
            }
        };

        if (method === 'GET') {
            Object.entries(params).forEach(([key, value]) => {
                if (value !== null && value !== undefined) {
                    url.searchParams.append(key, value);
                }
            });
        } else {
            options.body = JSON.stringify(params);
        }

        const response = await fetch(url, options);
        if (!response.ok) {
            throw new Error(`API error: ${response.status}`);
        }
        return response.json();
    }

    getStoreName(objectType) {
        const mapping = {
            'thirdparty': 'thirdparties',
            'contact': 'contacts',
            'product': 'products'
        };
        return mapping[objectType] || objectType;
    }

    async openDatabase() {
        // Implémentation avec idb ou IndexedDB natif
        // ...
    }
}
```

---

## Gestion des conflits (UI)

### Écran de résolution recommandé

```
+--------------------------------------------------+
|  Conflit détecté sur: Entreprise ABC             |
|  Object: thirdparty #123                         |
+--------------------------------------------------+
|                                                  |
|  Champ: nom                                      |
|  +--------------------+  +--------------------+  |
|  | Version Client     |  | Version Serveur    |  |
|  | "ABC Corporation"  |  | "ABC Corp"         |  |
|  +--------------------+  +--------------------+  |
|                                                  |
|  Champ: email                                    |
|  +--------------------+  +--------------------+  |
|  | client@abc.fr      |  | server@abc.fr      |  |
|  +--------------------+  +--------------------+  |
|                                                  |
+--------------------------------------------------+
|  [Garder Client]  [Garder Serveur]  [Fusionner]  |
+--------------------------------------------------+
```

### Flux de résolution

1. Afficher les conflits en attente (`GET /sync/conflicts`)
2. Présenter les différences champ par champ
3. Laisser l'utilisateur choisir pour chaque champ
4. Envoyer la resolution (`POST /sync/conflicts/{id}/resolve`)

---

## Codes d'erreur

| Code HTTP | Description |
|-----------|-------------|
| 400 | Requête invalide (paramètre manquant ou invalide) |
| 401 | Token JWT invalide ou expiré |
| 404 | Client non enregistré ou conflit non trouvé |
| 500 | Erreur serveur interne |

**Exemple de réponse d'erreur:**

```json
{
    "error": "client_uuid is required"
}
```

---

## Bonnes pratiques

### 1. Synchronisation incrémentale

Toujours utiliser `last_sync_at` pour ne récupérer que les modifications depuis le dernier sync.

### 2. Ordre des opérations

1. **Push** les modifications locales d'abord
2. **Pull** les nouvelles données ensuite
3. Cela minimise les conflits

### 3. Gestion du mode offline

```javascript
// Détecter l'état de connexion
window.addEventListener('online', () => syncManager.fullSync());
window.addEventListener('offline', () => showOfflineIndicator());

// Vérifier avant chaque opération
if (navigator.onLine) {
    await syncManager.fullSync();
}
```

### 4. Retry avec backoff

```javascript
async function syncWithRetry(maxRetries = 3) {
    for (let i = 0; i < maxRetries; i++) {
        try {
            return await syncManager.fullSync();
        } catch (error) {
            if (i === maxRetries - 1) throw error;
            await sleep(Math.pow(2, i) * 1000); // Backoff exponentiel
        }
    }
}
```

### 5. Stockage du tms

Toujours conserver le `tms` des objets lors du pull. Ce timestamp est essentiel pour la détection des conflits lors du push.

### 6. IDs temporaires

Pour les créations, utiliser des IDs temporaires (ex: `local-{timestamp}`) et les remplacer par les vrais IDs serveur après le push via `id_mapping`.

---

## Changelog

- **v1.0.0** (2025-01): Implémentation initiale Phase 1 (MVP)
  - Types supportés: thirdparty, contact, product
  - Détection de conflits basée sur tms
  - Résolution manuelle des conflits
