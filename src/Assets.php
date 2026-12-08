<?php

declare(strict_types=1);

namespace JSTools;

final class Assets {
	/** @return array{script:string,styles:list<string>} */
	public function app(): array {
		$path = JS_TOOLS_PATH . 'build/.vite/manifest.json';
		if (!is_readable($path)) {
			throw new \RuntimeException(__('JS Tools frontend build is missing. Run npm run build in the plugin directory.', 'js-tools'));
		}
		$manifest = json_decode((string) file_get_contents($path), true);
		$entry = is_array($manifest) ? ($manifest['frontend/main.tsx'] ?? null) : null;
		if (!is_array($entry) || !is_string($entry['file'] ?? null)) {
			throw new \RuntimeException(__('JS Tools frontend manifest is invalid. Rebuild the frontend.', 'js-tools'));
		}
		$styles = [];
		$visited = [];
		$visit = function (string $key) use (&$visit, &$visited, &$styles, $manifest): void {
			if (isset($visited[$key])) {
				return;
			}
			$visited[$key] = true;
			$chunk = $manifest[$key] ?? null;
			if (!is_array($chunk) || !is_string($chunk['file'] ?? null) || !is_array($chunk['imports'] ?? []) || !is_array($chunk['dynamicImports'] ?? []) || !is_array($chunk['css'] ?? [])) {
				throw new \RuntimeException(__('JS Tools frontend manifest has an invalid chunk. Rebuild the frontend.', 'js-tools'));
			}
			$this->url($chunk['file']);
			foreach (array_merge($chunk['imports'] ?? [], $chunk['dynamicImports'] ?? []) as $import) {
				if (!is_string($import)) {
					throw new \RuntimeException(__('JS Tools frontend manifest has an invalid import. Rebuild the frontend.', 'js-tools'));
				}
				$visit($import);
			}
			foreach ($chunk['css'] ?? [] as $css) {
				if (!is_string($css)) {
					throw new \RuntimeException(__('JS Tools frontend manifest has an invalid stylesheet. Rebuild the frontend.', 'js-tools'));
				}
				$styles[] = $this->url($css);
			}
		};
		$visit('frontend/main.tsx');
		if ($styles === []) {
			throw new \RuntimeException(__('JS Tools frontend stylesheet is missing. Rebuild the frontend.', 'js-tools'));
		}
		return ['script' => $this->url($manifest['frontend/main.tsx']['file']), 'styles' => array_values(array_unique($styles))];
	}

	private function url(string $file): string {
		if (!preg_match('~^assets/[a-zA-Z0-9_./-]+$~D', $file) || str_contains($file, '..') || !is_file(JS_TOOLS_PATH . 'build/' . $file)) {
			throw new \RuntimeException(__('JS Tools frontend asset is missing or invalid. Rebuild the frontend.', 'js-tools'));
		}
		return JS_TOOLS_URL . 'build/' . $file;
	}
}
