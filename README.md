# Todo App - Pemrograman Web A

## Identitas
| Name           | NRP        |
| ------         | -----      |
| Farrel Rizqi Pangestu | 5025251187 |

## Deskripsi
Migrasi CRUD backend ke RESTful API (folder `api/`) menggunakan method GET, POST, PUT, PATCH, DELETE, lengkap dengan response code sukses dan error, serta autentikasi API Key.

Base URL : `http://localhost/5025251187_ToDo-App-e06/api`

Header   : `X-API-Key: todo-farrel-key-2026`

### Endpoint

| Method | Endpoint | Fungsi | Sukses |
| --- | --- | --- | --- |
| GET | `/api/tasks` | Daftar task | 200 |
| GET | `/api/tasks/{id}` | Detail task | 200 |
| POST | `/api/tasks` | Tambah task | 201 |
| PUT | `/api/tasks/{id}` | Ganti seluruh data task | 200 |
| PATCH | `/api/tasks/{id}` | Ubah sebagian data task | 200 |
| DELETE | `/api/tasks/{id}` | Hapus task | 204 |
| POST / DELETE | `/api/tasks/{id}/image` | Upload / hapus gambar | 200 / 204 |
| GET | `/api/users`, `/api/users/{id}`, `/api/users/me` | Data user | 200 |

Response code error yang ditangani: 400, 401, 403, 404, 405, 413, 415, 422.

## Uji Endpoints

GET

<img width="706" height="708" alt="image" src="https://github.com/user-attachments/assets/4e80ba4c-aa2d-48d3-9153-691399ac71c9" />

POST

<img width="716" height="707" alt="image" src="https://github.com/user-attachments/assets/4c40d94b-7e6e-45ad-b16b-dadb5b4fee7e" />

PUT

<img width="706" height="711" alt="image" src="https://github.com/user-attachments/assets/6c6dff5f-c17d-4479-a7bf-9017978284a2" />

PATCH

<img width="706" height="704" alt="image" src="https://github.com/user-attachments/assets/a7224f7c-7625-4c54-bcc6-7b230adc6783" />

DELETE

<img width="712" height="700" alt="image" src="https://github.com/user-attachments/assets/9e0fe6c3-9589-47f7-a481-b235728d4fd7" />

## Uji Response Code Error

400 Bad Request (JSON tidak valid)

<img width="708" height="713" alt="image" src="https://github.com/user-attachments/assets/b19ccbbb-9a61-4e9c-aabd-06fb3f906552" />

401 Unauthorized (tanpa API key)

<img width="710" height="708" alt="image" src="https://github.com/user-attachments/assets/9c362d66-0264-4b8f-aa13-52fcec505321" />

403 Forbidden (mengubah task milik user lain)

<img width="711" height="710" alt="image" src="https://github.com/user-attachments/assets/333f425a-40a8-420d-a62d-db957c9b1aaa" />

404 Not Found (user tidak ada)

<img width="708" height="706" alt="image" src="https://github.com/user-attachments/assets/8c71b65c-95bb-483b-9f18-18bdbe5beed1" />

405 Method Not Allowed

<img width="713" height="701" alt="image" src="https://github.com/user-attachments/assets/e8cc78fd-6a1a-44c8-b9c4-96eec5228a12" />

422 Unprocessable Entity (data tidak valid)

<img width="708" height="698" alt="image" src="https://github.com/user-attachments/assets/9c5f931a-a5e1-42f7-89e9-55e7c0b28234" />
