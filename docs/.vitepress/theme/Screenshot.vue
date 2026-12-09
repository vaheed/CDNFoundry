<script setup lang="ts">
import { computed, ref } from 'vue'
import { useData, withBase } from 'vitepress'

// Browser capture specs generate both themes from disposable panel, Fleet, and Grafana fixtures.
// width and height are the capture's pixel size; tests/docs/check_screenshots.py checks them against the file.
// The page shows every capture in the same 600 by 400 frame; selecting it opens the full-size image in a modal.
const props = withDefaults(
  defineProps<{ name: string; alt: string; caption?: string; width?: number | string; height?: number | string }>(),
  { caption: '', width: 1440, height: 900 },
)
const { isDark } = useData()
const source = computed(() => withBase(`/screenshots/${isDark.value ? 'dark' : 'light'}/${props.name}.png`))
const dialog = ref<HTMLDialogElement | null>(null)

function open(): void {
  dialog.value?.showModal()
}

function close(): void {
  dialog.value?.close()
}

// A click on the backdrop lands on the dialog element itself, not on its content.
function closeFromBackdrop(event: MouseEvent): void {
  if (event.target === dialog.value) close()
}
</script>

<template>
  <figure class="cdnf-shot">
    <button type="button" class="cdnf-shot-open" @click="open">
      <img :src="source" :alt="alt" :width="width" :height="height" loading="lazy" />
      <span class="cdnf-sr-only">Open the full-size image</span>
    </button>
    <figcaption v-if="caption">{{ caption }}</figcaption>
    <dialog ref="dialog" class="cdnf-shot-dialog" :aria-label="alt" @click="closeFromBackdrop">
      <div class="cdnf-shot-dialog-bar">
        <span class="cdnf-shot-dialog-title">{{ caption || alt }}</span>
        <button type="button" class="cdnf-shot-close" @click="close">Close</button>
      </div>
      <img :src="source" :alt="alt" :width="width" :height="height" />
    </dialog>
  </figure>
</template>
