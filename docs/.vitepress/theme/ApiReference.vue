<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useData, withBase } from 'vitepress'

// The API reference renders the OpenAPI contract these pages were built with. Scalar is bundled with the site and
// runs only in the browser. It sends nothing anywhere: the request client, the AI agent and telemetry are off, no
// proxy is set, and it uses the documentation fonts instead of loading its own.
type Instance = { destroy: () => void; updateConfiguration: (configuration: Record<string, unknown>) => void }

const { isDark } = useData()
const container = ref<HTMLElement | null>(null)
const failed = ref(false)
let instance: Instance | null = null

function configuration(): Record<string, unknown> {
  return {
    url: withBase('/openapi.json'),
    theme: 'none',
    layout: 'modern',
    withDefaultFonts: false,
    telemetry: false,
    agent: { disabled: true },
    hideClientButton: true,
    hideTestRequestButton: true,
    hideDarkModeToggle: true,
    forceDarkModeState: isDark.value ? 'dark' : 'light',
    showDeveloperTools: 'never',
    showToolbar: 'never',
    documentDownloadType: 'json',
    operationTitleSource: 'summary',
    hideModels: false,
    defaultOpenFirstTag: false,
  }
}

onMounted(async () => {
  try {
    const [{ createApiReference }] = await Promise.all([
      import('@scalar/api-reference'),
      import('@scalar/api-reference/style.css'),
    ])
    if (container.value) instance = createApiReference(container.value, configuration() as never) as Instance
  } catch {
    failed.value = true
  }
})

watch(isDark, () => instance?.updateConfiguration(configuration()))

onBeforeUnmount(() => {
  instance?.destroy()
  instance = null
  document.body.classList.remove('light-mode', 'dark-mode')
})
</script>

<template>
  <div class="cdnf-api">
    <p v-if="failed" class="cdnf-api-failed">
      The API reference could not load. Read the
      <a :href="withBase('/openapi.json')">OpenAPI contract</a> or the
      <a :href="withBase('/reference/api/endpoints')">endpoint catalog</a> instead.
    </p>
    <div ref="container" />
  </div>
</template>
