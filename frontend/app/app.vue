<template>
  <NuxtRouteAnnouncer />
  <NuxtPage />
</template>

<style>
:root {
  --brand: #444;
  --bg: #f6f7f9;
  --card: #ffffff;
  --text: #1d2330;
  --muted: #5b6475;
  --border: #e2e5ea;
}
* { box-sizing: border-box; }
body {
  margin: 0;
  font-family: system-ui, -apple-system, 'Segoe UI', Roboto, 'Noto Sans', 'Noto Sans SC', sans-serif;
  background: var(--bg);
  color: var(--text);
}
</style>
