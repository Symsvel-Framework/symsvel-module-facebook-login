<script lang="ts">
  import { onMount } from 'svelte';
  import { api } from '#lib/api/client.js';
  import { uiLanguage } from '#lib/api/locales.js';
  import { browserProof, prepareRedirect } from './flow';
  import { facebookLabels } from './labels';

  let { disabled, onBusyChange }: { disabled: boolean; onBusyChange: (value: boolean) => void } = $props();
  let enabled = $state(false);
  let busy = $state(false);
  let error = $state(false);
  const t = $derived(facebookLabels($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language)));

  onMount(() => {
    let active = true;
    void api<{ enabled: boolean }>('/apiopen/facebook-login/status', { method: 'POST', public: true })
      .then(result => { if (active) enabled = result.enabled === true; }).catch(() => {});
    return () => { active = false; };
  });

  async function start(): Promise<void> {
    if (disabled || busy || !enabled) return;
    busy = true; error = false; onBusyChange(true);
    try {
      const proof = browserProof();
      const result = await api<{ authorization_url: string }>('/apiopen/facebook-login/start', {
        method: 'POST', public: true, body: JSON.stringify({ browser_proof: proof })
      });
      const url = prepareRedirect(result.authorization_url, proof, 'login', location.origin, sessionStorage);
      location.assign(url.href);
    } catch {
      error = true; busy = false; onBusyChange(false);
    }
  }
</script>

{#if enabled}
  <div class="form facebook-login">
    <button type="button" disabled={disabled || busy} onclick={start}>{busy ? t.connecting : t.continue}</button>
    {#if error}<p class="alert" role="alert">{t.failed}</p>{/if}
  </div>
{/if}

<style>
  .facebook-login { margin-top: 1rem; }
</style>
