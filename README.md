# Tura Servis API belgesi

[api.turaservis.com](https://api.turaservis.com) — Tura Servis REST API ve MCP başvuru belgesi.

- `openapi.json`: API tanımı (OpenAPI 3.1). Elle düzenlenmez; `tools/generate.php` üretir.
- `index.html`: tanımı [Scalar](https://github.com/scalar/scalar) ile gösteren tek sayfa (derleme yok).
- Yayın: GitHub Pages, `main` dalının kökü; alan adı `CNAME` dosyasında.

## Güncelleme

Uç nokta açıklamaları ve parametreler Tura Servis'in MCP araçlarından gelir (tek kaynak); girizgâh
metni `tools/intro.md` dosyasındadır. Bütün eklentilerin kurulu olduğu bir geliştirme kurulumunda:

```bash
php tools/generate.php ../turaservis > openapi.json
```

Çekirdekte ya da bir eklentide uç nokta eklenince veya değişince belge yeniden üretilip gönderilir.
