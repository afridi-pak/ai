# apix on Render (PHP / Docker)

তোমার PHP API (index.php, api.php, admin.php) Render এ চালানোর package।
Render সরাসরি PHP চালায় না, তাই Docker দিয়ে চালানো হচ্ছে।

## Steps

1. GitHub এ নতুন repo বানাও, নাম দাও `apix`।
2. এই zip এর সব file repo তে upload করো (Dockerfile, render.yaml, index.php, api.php, admin.php, .htaccess)।
3. Render page এ **GitHub** connect করে `apix` repo select করো।
4. Settings:
   - Name: `apix`
   - Runtime / Language: **Docker**
   - Branch: `main`
   - Root Directory: খালি রাখো
   - Instance Type: **Free**
5. **Deploy Web Service** চাপো। Build শেষ হলে link পাবে, যেমন `https://apix.onrender.com`

## Links

- Site: `https://apix.onrender.com/`
- API: `https://apix.onrender.com/v1`
- Admin: `https://apix.onrender.com/admin` (প্রথমবার admin password set করতে হবে)

Worker এর API base হবে: `https://apix.onrender.com/v1`

## সতর্কতা

- Render free plan প্রায় ১৫ মিনিট ব্যবহার না হলে sleep করে; জাগতে প্রায় ১ মিনিট লাগে।
- Free filesystem স্থায়ী না — redeploy/restart এ data (admin password, user, API key) মুছে যেতে পারে, আবার set করতে হবে।
