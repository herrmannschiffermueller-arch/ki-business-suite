</main>
<footer class="mx-auto max-w-[1400px] px-4 pb-8 pt-4 text-xs text-leise sm:px-6 nicht-drucken">
  KI Business Suite - Intelligente Lösungen für Unternehmen
</footer>
</div><?php // Rahmen neben der Seitenleiste (siehe kopf.php) ?>
</div>
<script src="<?= e(asset('js/app.js')) ?>" defer></script>
<?php foreach ($zusatzSkripte ?? [] as $skript): ?>
<script src="<?= e(asset($skript)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
