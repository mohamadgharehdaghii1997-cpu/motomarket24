import re, sys, json, urllib.request, urllib.parse, http.cookiejar
sys.stdout.reconfigure(encoding="utf-8")
jar = http.cookiejar.CookieJar(); op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
home = op.open("http://localhost:8080/shop/").read().decode("utf-8", "replace")
nonce = re.search(r'motomarket-public-search"[^>]*data-nonce="([0-9a-f]+)"', home) or re.search(r'data-nonce="([0-9a-f]+)"', home)
r = op.open("http://localhost:8080/wp-admin/admin-ajax.php", urllib.parse.urlencode({"action": "motomarket_public_suggest", "nonce": nonce.group(1), "term": "Zeta", "category_id": 0}).encode()).read().decode("utf-8", "replace")
js = json.loads(r); names = [i.get("title") or i.get("name") for i in js.get("data", [])]
print("suggestions for 'Zeta':", names)
