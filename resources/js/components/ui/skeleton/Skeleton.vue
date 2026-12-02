<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"

interface SkeletonProps {
  class?: HTMLAttributes["class"]
}

const props = defineProps<SkeletonProps>()
</script>

<template>
  <!--
    Kilau bergerak (`motion-shimmer`) memberi sinyal "sedang memuat" yang
    lebih jelas daripada pulse opacity, dan otomatis berhenti saat pengguna
    memilih reduced motion.
  -->
  <div
    data-slot="skeleton"
    :class="cn('relative overflow-hidden rounded-md bg-primary/10', props.class)"
  >
    <span aria-hidden="true" class="motion-shimmer absolute inset-0" />
  </div>
</template>
