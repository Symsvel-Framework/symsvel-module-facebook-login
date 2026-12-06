<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { appApi, logoutApp } from '#lib/api/session.js';
  import { browserProof, prepareRedirect } from './flow';
  import { facebookLabels } from './labels';
  import { readProfileStatus, profileActions, confirmedUnlink, type ProfileStatus } from './profile';
  let { language }: { language: string } = $props();
  const t = $derived(facebookLabels(language));
  let status = $state<ProfileStatus | null>(null);
  const actions = $derived(status ? profileActions(status) : { link: false, unlink: false });
  let loading = $state(true);
  let busy = $state(false);
  let error = $state(false);
  let confirming = $state(false);
  let password = $state('');
  let factor = $state('');
  let active = false;
  onMount(() => {
    active = true;
    void load();
    return () => { active = false; password = ''; factor = ''; };
  });
  async function load(): Promise<void> {
    loading = true; error = false; status = null;
    try {
      const result = await appApi<unknown>('/api/facebook-login/profile/status', { method: 'POST' });
      if (active) status = readProfileStatus(result);
    } catch { if (active) error = true; }
    finally { if (active) loading = false; }
  }
  async function link(): Promise<void> {
    if (!actions.link || busy || loading) return;
    busy = true; error = false;
    try {
      const proof = browserProof();
      const result = await appApi<{ authorization_url: string }>('/api/facebook-login/profile/start', {
        method: 'POST', body: JSON.stringify({ browser_proof: proof })
      });
      if (!active) return;
      const url = prepareRedirect(result.authorization_url, proof, 'link', location.origin, sessionStorage);
      location.assign(url.href);
    } catch { if (active) { error = true; busy = false; } }
  }
  function cancel(): void {
    confirming = false; password = ''; factor = ''; error = false;
  }
  async function unlink(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!actions.unlink || !confirming || busy || !password) return;
    busy = true; error = false;
    const body = JSON.stringify({ password, factor_code: factor.trim() || null });
    password = ''; factor = '';
    try {
      const result = await appApi<unknown>('/api/facebook-login/profile/unlink', { method: 'POST', body });
      if (!confirmedUnlink(result)) throw new Error('Invalid unlink response');
      await logoutApp();
      await goto(resolve('/login'), { replaceState: true });
    } catch { if (active) error = true; }
    finally { if (active) busy = false; }
  }
</script>

<h2>{t.title}</h2>
{#if loading}
  <p role="status">{t.loading}</p>
{:else if status}
  <p>{status.linked ? t.linked : t.notLinked}</p>
  {#if !status.enabled}<p>{t.disabled}</p>{/if}
  {#if error}<p class="alert" role="alert">{confirming ? t.unlinkFailed : t.linkFailed}</p>{/if}
  {#if actions.link}
    <div class="form"><button type="button" disabled={busy} onclick={link}>{busy ? t.connecting : t.link}</button></div>
  {:else if actions.unlink}
    {#if confirming}
      <form class="form" onsubmit={unlink}>
        <p>{t.unlinkHelp}</p>
        <label for="facebook-unlink-password">{t.password}</label>
        <input id="facebook-unlink-password" type="password" autocomplete="current-password" required bind:value={password} disabled={busy} />
        <label for="facebook-unlink-factor">{t.factor}</label>
        <input id="facebook-unlink-factor" autocomplete="one-time-code" maxlength="32" bind:value={factor} disabled={busy} />
        <button type="submit" disabled={busy || !password}>{busy ? t.connecting : t.unlink}</button>
        <button type="button" disabled={busy} onclick={cancel}>{t.cancelled}</button>
      </form>
    {:else}
      <div class="form"><button type="button" onclick={() => { confirming = true; error = false; }}>{t.unlink}</button></div>
    {/if}
  {/if}
{:else if error}
  <p class="alert" role="alert">{t.profileFailed}</p>
  <div class="form"><button type="button" onclick={load}>{t.retry}</button></div>
{/if}
<style>
  h2 { font-size: 1.05rem; margin: 0 0 4px; }
</style>
