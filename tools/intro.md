Tura Servis'in REST API'si. Panelde yapılan her iş API ile de yapılır: servis kabulü, durum akışı,
kalem ve tahsilat, teslim, müşteriler, cihazlar, tanımlar, ayarlar ve raporlar. API panelle **aynı
servisleri** kullanır; doğrulama, iş kuralları, izinler ve işlem kayıtları aynıdır. Kurulu eklentiler
(Ekip, Depo, Teklif ve Garanti, Ürün Takibi, Yerinde Servis ve Bakım) kendi uç noktalarını ekler.

Aynı işlemler **MCP sunucusu** üzerinden yapay zekâ asistanlarına (Claude vb.) araç olarak açılır;
her uç noktanın açıklamasında karşılık gelen MCP aracının adı yazar.

Her kurulum kendi adresinde çalışır: REST API `https://{alanadınız}/api/v1`, MCP `https://{alanadınız}/mcp`.

## Anahtar

Anahtarlar panelde **Profil → API Anahtarları**'ndan oluşturulur.

- **Yetki:** *Yalnız okuma* (yalnız GET) ya da *Okuma ve yazma*.
- **Geçerlilik:** 30 gün, 90 gün, 1 yıl ya da süresiz.
- Anahtarın düz metni yalnız oluşturulduğu anda bir kez gösterilir.
- Anahtar sahibinin görevindeki izinlerle çalışır: panelde yapamadığınızı API ile de yapamazsınız.
- Anahtarı silmek, onunla yapılan istekleri hemen durdurur; kullanıcı pasife alınırsa anahtarları da
  çalışmaz.

```bash
curl https://ornek.com/api/v1/me \
  -H "Authorization: Bearer 1|tura_..." \
  -H "Accept: application/json"
```

## İzinler

API panelle aynı izinleri kullanır: `api.{x}` adlı uç nokta panelin `panel.{x}` iznini ister (her uç
noktanın açıklamasında yazar). Ayrı bir API yetki listesi yoktur. `me`, `dashboard`, `search` ve
`profile` uç noktaları izin istemez. Panelde form sayfası olan yerlerde API formun seçeneklerini
döndürür (`…/options`).

Ekip eklentisindeki "yalnız kendi işleri" kapsamı API'de de geçerlidir: kapsam dışındaki kayıt `404`
döner.

Bilerek yalnız panelde kalanlar: sistem güncellemesi, eklenti açma / kapama, yedekleme ayarları,
kendi e-posta / parola / oturum / iki adımlı doğrulama ayarlarınız ve anahtar oluşturma.

## Yanıt biçimi

| Durum | Gövde |
|---|---|
| Tek kayıt / veri | `{ "data": { … } }` |
| Liste | `{ "data": [ … ], "meta": { "current_page", "last_page", "per_page", "total", … } }`; sayfa `?page=2` |
| İşlem | `{ "message": "…", "data": … }`; oluşturmada `201` |
| Hata | `{ "message": "…", "errors": { "alan": ["…"] } }` |

- **Tutarlar** yanıtlarda **kuruş** olarak (tamsayı) döner: `12550` = 125,50 TL. Gönderirken TL
  yazılır: `"unit_price": "125.50"` ya da `"125,50"`.
- **Tarihler** ISO 8601, günler `YYYY-AA-GG` biçimindedir.
- **Kimlikler** UUID'dir.

## Hatalar

| Kod | Anlamı |
|---|---|
| 401 | Anahtar yok, yanlış ya da süresi dolmuş |
| 403 | İzin yok, yalnız okuma anahtarıyla yazma denemesi ya da kullanıcı pasif |
| 404 | Kayıt yok ya da kapsamınız dışında |
| 422 | Doğrulama hatası (`errors`) ya da iş kuralı (ör. "Kabul edilmiş kayda kalem girilmez") |
| 429 | İstek sınırı aşıldı (`Retry-After` başlığına bakın) |

İş kuralları paneldekiyle aynıdır: kalem yalnız işlemdeyken girilir; tahsilat yalnız Hazır durumunda
ya da teslimden sonra girilir; teslim yalnız Hazır durumundan yapılır ve kalan borç ya tahsil edilir
ya da `unpaid=true` ile "sonra ödenecek" işaretlenir.

## İstek sınırı

Anahtar başına dakikada 120 istek (sunucuda `TURASERVIS_API_RATE_LIMIT`). Bir MCP araç çağrısı iki
istek sayılır. API ve MCP sunucuda `TURASERVIS_API_ENABLED=false` ile tamamen kapatılabilir.

## Örnek: servis kabulünden teslime

```bash
# Yeni cihazla kabul
curl -X POST https://ornek.com/api/v1/service \
  -H "Authorization: Bearer …" -H "Content-Type: application/json" \
  -d '{"account_id":"…","equipment":{"equipment_category_id":"…","model":"X1","serial_no":"KL-1"},"complaint":"Soğutmuyor"}'

# İşleme al, kalem ekle, Hazır'a geçir, teslim et
curl -X POST  …/api/v1/service/{id}/start
curl -X POST  …/api/v1/service/{id}/items   -d '{"type":"part","description":"Gaz","quantity":1,"unit_price":"500","tax_rate":20}'
curl -X PATCH …/api/v1/service/{id}/status  -d '{"status":"ready"}'
curl -X POST  …/api/v1/service/{id}/deliver -d '{"recipient_name":"Ayşe Yılmaz","payment_amount":"600","payment_method":"card"}'
```

Kabul üç biçimde yapılır: kayıtlı cihazla (`equipment_id`), el değiştiren cihazla (`equipment_id`,
`transfer=true` ve yeni sahip) ya da yeni cihazla (`equipment {…}` ve müşteri). Seçenekler
`GET /service/options` uç noktasından gelir.

## MCP (yapay zekâ asistanları)

MCP sunucusu API'nin üstündedir: her araç bir API uç noktasına iç istek yapar. Araçlar yalnız izni
olan kullanıcıya, yazan araçlar yalnız okuma-yazma anahtarına listelenir. Dosya yükleyen ya da PDF
döndüren uç noktaların (fotoğraf, fiş PDF'i, döküm PDF'i, logo) MCP aracı yoktur.

**Claude Code:**

```bash
claude mcp add --transport http tura-servis https://ornek.com/mcp \
  --header "Authorization: Bearer 1|tura_..."
```

**Claude Desktop ya da başka bir istemci** (`mcpServers` ayarı):

```json
{
  "mcpServers": {
    "tura-servis": {
      "type": "http",
      "url": "https://ornek.com/mcp",
      "headers": { "Authorization": "Bearer 1|tura_..." }
    }
  }
}
```

Bağlandıktan sonra asistana örneğin "Teslim bekleyen cihazları listele" ya da "Bugünkü yerinde
ziyaretlerimi göster" denebilir. Asistan geri alınamaz işlemlerden önce onay ister.

## Eklenti geliştirenler için

Eklenti API rotalarını `api.routes.register` kancasında ekler (rota `api.{x}` → izin `panel.{x}`),
MCP araçlarını `mcp.tools` filtresiyle `App\Mcp\ApiTool` olarak ekler. Ayrıntı: çekirdek deposundaki
`AGENTS.md` → *Module system*.
