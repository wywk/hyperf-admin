<script setup lang="ts">
import { computed } from 'vue'
import { RouterView } from 'vue-router'
import { i18n, elementLocale } from '@/i18n'

// locale 是 ref，切换语言时 computed 重算，ElConfigProvider 同步组件库文案
const locale = computed(() => {
  // 读取一次以建立响应式依赖
  void i18n.global.locale.value
  return elementLocale()
})
</script>

<template>
  <!-- 全局语言包：分页、空数据、日期等组件库文案随语言切换 -->
  <el-config-provider :locale="locale">
    <RouterView />
  </el-config-provider>
</template>
