<script setup lang="ts">
defineProps<{
    message?: string;
}>();
</script>

<template>
    <!--
      Pesan error memakai `v-if` (bukan `v-show`) agar transisinya berjalan:
      error yang muncul setelah submit menggeser turun dengan halus alih-alih
      mengagetkan.
    -->
    <Transition name="rise">
        <div v-if="message">
            <p class="text-sm text-red-600 dark:text-red-500">
                {{ message }}
            </p>
        </div>
    </Transition>
</template>
