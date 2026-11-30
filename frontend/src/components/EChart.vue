<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import * as echarts from 'echarts/core'
import { BarChart, LineChart, PieChart } from 'echarts/charts'
import {
  GridComponent,
  LegendComponent,
  TitleComponent,
  TooltipComponent,
} from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'
import type { EChartsCoreOption } from 'echarts/core'
import { useTheme } from '@/composables/theme'

echarts.use([
  BarChart,
  LineChart,
  PieChart,
  GridComponent,
  TooltipComponent,
  LegendComponent,
  TitleComponent,
  CanvasRenderer,
])

const props = defineProps<{
  option: EChartsCoreOption
  height?: string
}>()

const { isDark } = useTheme()
const el = ref<HTMLDivElement | null>(null)
let chart: echarts.ECharts | null = null
let observer: ResizeObserver | null = null

function render(): void {
  if (!el.value) return
  if (!chart) {
    chart = echarts.init(el.value, isDark.value ? 'dark' : undefined, { renderer: 'canvas' })
    observer = new ResizeObserver(() => chart?.resize())
    observer.observe(el.value)
  }
  chart.setOption(props.option, true)
}

function dispose(): void {
  observer?.disconnect()
  observer = null
  chart?.dispose()
  chart = null
}

onMounted(render)
onBeforeUnmount(dispose)

watch(() => props.option, render, { deep: true })
// 主题切换时重建实例，保证暗色/亮色主题正确套用
watch(isDark, () => {
  dispose()
  render()
})
</script>

<template>
  <div ref="el" class="echart" :style="{ height: height || '260px' }" />
</template>

<style scoped>
.echart {
  width: 100%;
}
</style>
