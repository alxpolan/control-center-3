<template>
  <div class="security-card">
    <div class="card-header">
      <div class="header-icon">
        <ion-icon name="key-outline"></ion-icon>
      </div>
      <div>
        <h3>Passkeys</h3>
        <p>Sign in with your fingerprint, face or device PIN instead of a password</p>
      </div>
    </div>

    <div class="card-content">
      <p v-if="error" class="message error" role="alert">{{ error }}</p>
      <p v-if="loading" class="message">Loading passkeys…</p>
      <p v-else-if="loaded && !passkeys.length && !adding" class="message">You have no passkeys yet.</p>

      <div v-for="passkey in passkeys" :key="passkey.id" class="passkey">
        <div>
          <h4>{{ passkey.name }}</h4>
          <p>
            Added {{ formatDate(passkey.created_at) }} ·
            {{ passkey.last_used_at ? `Last used ${formatDate(passkey.last_used_at)}` : "Never used" }}
          </p>
        </div>
        <button v-if="removing !== passkey.id" type="button" class="text-button" @click="removing = passkey.id">
          Remove
        </button>
        <div v-else class="confirm">
          <button type="button" class="text-button" @click="removing = 0">Cancel</button>
          <button type="button" class="text-button danger" :disabled="busy" @click="remove(passkey.id)">
            Remove passkey
          </button>
        </div>
      </div>

      <form v-if="adding" class="add-form" @submit.prevent="add">
        <label for="passkey-name">Name</label>
        <input id="passkey-name" v-model="name" type="text" maxlength="100" placeholder="For example: MacBook" />
        <label for="passkey-password">Your Fringelo password</label>
        <input id="passkey-password" v-model="password" type="password" autocomplete="current-password" required />
        <div class="form-actions">
          <button type="submit" class="primary" :disabled="busy">{{ busy ? "Waiting…" : "Continue" }}</button>
          <button type="button" class="text-button" :disabled="busy" @click="closeForm">Cancel</button>
        </div>
      </form>

      <button v-else-if="supported && loaded" type="button" class="primary" @click="adding = true">
        <ion-icon name="add-outline"></ion-icon>
        Add a passkey
      </button>
      <p v-if="!supported" class="message">This browser does not support passkeys.</p>
    </div>
  </div>
</template>

<script lang="ts">
import { defineComponent } from "vue";
import {
  addPasskey,
  deletePasskey,
  listPasskeys,
  passkeyErrorMessage,
  passkeysSupported,
  type Passkey,
} from "@/utils/passkeys";

export default defineComponent({
  name: "PasskeysCard",
  data() {
    return {
      passkeys: [] as Passkey[],
      supported: passkeysSupported(),
      loading: true,
      loaded: false,
      adding: false,
      busy: false,
      removing: 0,
      name: "",
      password: "",
      error: "",
    };
  },
  async created() {
    try {
      this.passkeys = await listPasskeys();
      this.loaded = true;
    } catch (error) {
      this.error = passkeyErrorMessage(error);
    } finally {
      this.loading = false;
    }
  },
  methods: {
    formatDate(timestamp: number) {
      return new Date(timestamp * 1000).toLocaleDateString(undefined, { dateStyle: "medium" });
    },
    closeForm() {
      this.adding = false;
      this.name = "";
      this.password = "";
      this.error = "";
    },
    async add() {
      this.busy = true;
      this.error = "";
      try {
        this.passkeys.unshift(await addPasskey(this.name, this.password));
        this.closeForm();
      } catch (error) {
        this.error = passkeyErrorMessage(error);
      } finally {
        this.busy = false;
      }
    },
    async remove(id: number) {
      this.busy = true;
      this.error = "";
      try {
        await deletePasskey(id);
        this.passkeys = this.passkeys.filter((passkey) => passkey.id !== id);
        this.removing = 0;
      } catch (error) {
        this.error = passkeyErrorMessage(error);
      } finally {
        this.busy = false;
      }
    },
  },
});
</script>

<style scoped>
.security-card {
  background: var(--surface);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow);
  border: 1px solid var(--border);
  overflow: hidden;
}

.card-header {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 24px;
  border-bottom: 1px solid var(--border);
  background: var(--background);
}

.header-icon {
  width: 48px;
  height: 48px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--primary-color);
  color: white;
  border-radius: var(--radius);
}

.header-icon ion-icon {
  font-size: 24px;
}

h3,
h4 {
  margin: 0 0 4px;
  color: var(--text-primary);
  font-weight: 600;
  overflow-wrap: anywhere;
}

h3 {
  font-size: 18px;
}

h4 {
  font-size: 16px;
}

p {
  margin: 0;
  color: var(--text-secondary);
  font-size: 14px;
}

.card-content {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 16px;
  padding: 24px;
}

.message.error {
  color: var(--danger-color, #dc2626);
}

.passkey {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 20px;
  background: var(--background);
  border: 1px solid var(--border);
  border-radius: var(--radius);
}

.confirm,
.form-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.add-form {
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-width: 400px;
}

.add-form label {
  color: var(--text-primary);
  font-size: 14px;
  font-weight: 600;
}

.add-form input {
  height: 44px;
  padding: 0 12px;
  margin-bottom: 8px;
  border: 1px solid var(--border);
  border-radius: var(--radius);
  background: var(--background);
  color: var(--text-primary);
  font-size: 16px;
}

.primary {
  display: inline-flex;
  align-items: center;
  align-self: flex-start;
  gap: 6px;
  min-height: 40px;
  padding: 8px 16px;
  border: none;
  border-radius: var(--radius);
  background: var(--primary-color);
  color: white;
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
}

.primary:hover {
  background: var(--primary-hover);
}

.text-button {
  min-height: 40px;
  padding: 8px 12px;
  border: none;
  background: transparent;
  color: var(--text-secondary);
  font-size: 14px;
  font-weight: 500;
  cursor: pointer;
}

.text-button.danger {
  color: var(--danger-color, #dc2626);
}

button:disabled {
  opacity: 0.6;
  cursor: default;
}

@media (max-width: 768px) {
  .passkey {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
