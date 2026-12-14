<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useApi } from '@/api';
import SideSheet from '@/components/ui/SideSheet.vue';
import { useFormError } from '@/composables/useFormError';
import { useFormat } from '@/composables/useFormat';
import { useNotify } from '@/composables/useNotify';
import type { RestoreScriptResult, StorageTarget } from '@/types/api';

/**
 * Writes the password protected single-file restore (backupit-restore.php) to a storage target.
 * The password lives only in this component until it is sent; the server embeds its SHA-256 hash.
 */
const open = defineModel<boolean>({ required: true });
const props = defineProps<{ target: StorageTarget }>();

const MIN_LENGTH = 12;
const { t } = useI18n();
const fmt = useFormat();
const notify = useNotify();
const password = ref('');
const confirm = ref('');
const writing = ref(false);
const written = ref<RestoreScriptResult | null>(null);
const formError = useFormError();

const lengthOk = (v: string): true | string =>
  [...v].length >= MIN_LENGTH || t('storage.restoreScript.tooShort', { n: MIN_LENGTH });
const matchOk = (v: string): true | string =>
  v === password.value || t('storage.restoreScript.mismatch');
const valid = computed(() => lengthOk(password.value) === true && matchOk(confirm.value) === true);
const serverError = computed(
  () => formError.error.value?.params.password ?? formError.error.value?.message ?? null,
);

function reset(): void {
  password.value = '';
  confirm.value = '';
  written.value = null;
  formError.clear();
}
watch(open, (isOpen) => {
  if (isOpen) reset();
});

async function write(): Promise<void> {
  if (!valid.value) return;
  formError.clear();
  writing.value = true;
  try {
    written.value = await useApi().storage.writeRestoreScript(props.target.id, password.value);
    notify.success(t('storage.restoreScript.written'));
  } catch (e) {
    formError.handle(e);
  } finally {
    // The secret is never kept longer than the request.
    password.value = '';
    confirm.value = '';
    writing.value = false;
  }
}
</script>

<template>
  <SideSheet
    v-model="open"
    :title="t('storage.restoreScript.title')"
    :subtitle="target.name"
    :width="560"
    @hide="reset"
  >
    <div class="swbi-stack swbi-rs">
      <p>{{ t('storage.restoreScript.intro') }}</p>
      <div class="swbi-rs__note" role="note">
        <q-icon name="r_warning" size="20px" aria-hidden="true" />
        <span>{{ t('storage.restoreScript.warning') }}</span>
      </div>

      <section v-if="written" class="swbi-rs__done" role="status" data-testid="restore-script-done">
        <q-icon name="r_check_circle" size="20px" aria-hidden="true" />
        <div>
          <strong>{{ t('storage.restoreScript.written') }}</strong>
          <p class="swbi-mono">{{ written.path }} · {{ fmt.bytes(written.size_bytes) }}</p>
          <p>{{ t('storage.restoreScript.next') }}</p>
        </div>
      </section>

      <form v-else class="swbi-stack" autocomplete="off" @submit.prevent="write">
        <q-input
          v-model="password"
          outlined
          type="password"
          autocomplete="new-password"
          :label="t('storage.restoreScript.password')"
          :hint="t('storage.restoreScript.passwordHint', { n: MIN_LENGTH })"
          :rules="[lengthOk]"
          lazy-rules
        />
        <q-input
          v-model="confirm"
          outlined
          type="password"
          autocomplete="new-password"
          :label="t('storage.restoreScript.confirm')"
          :rules="[matchOk]"
          lazy-rules
        />
        <p v-if="serverError" class="swbi-rs__error" role="alert">{{ serverError }}</p>
        <div>
          <q-btn
            unelevated
            no-caps
            type="submit"
            color="primary"
            icon="r_upload_file"
            :label="t('storage.restoreScript.write')"
            :disable="!valid"
            :loading="writing"
          />
        </div>
      </form>
    </div>
  </SideSheet>
</template>

<style scoped>
.swbi-rs__note,
.swbi-rs__done {
  display: flex;
  gap: 10px;
  align-items: flex-start;
  padding: 10px 14px;
  border-radius: var(--swbi-radius-sm);
  font-size: 14px;
}
.swbi-rs__note {
  background: var(--swbi-warning-bg);
  color: var(--swbi-warning-text);
}
.swbi-rs__done {
  background: var(--swbi-success-bg);
  color: var(--swbi-success-text);
}
.swbi-rs__error {
  color: var(--swbi-danger-text);
}
</style>
