# ER-диаграмма базы данных Smart Hospital

Исходник диаграммы (Mermaid). GitHub отображает его как картинку; PNG-версия — [er-diagram.png](er-diagram.png).
Подробности (типы, индексы, CHECK) — в [sql/schema.sql](../sql/schema.sql).

```mermaid
erDiagram
    users ||--o| doctors : "профиль врача"
    users ||--o| patients : "профиль пациента"
    departments |o--o{ doctors : "работают в"
    doctors |o--o| departments : "заведует"
    doctors ||--o{ doctor_schedules : "расписание"
    patients ||--o{ appointments : "записывается"
    doctors ||--o{ appointments : "принимает"
    appointments |o--o| medical_records : "итог приёма"
    patients ||--o{ medical_records : "медкарта"
    doctors ||--o{ medical_records : "ведёт визит"
    medical_records ||--o{ diagnoses : "диагнозы"
    medical_records ||--o{ prescriptions : "назначения"

    users {
        int id PK
        varchar login UK "у пациента = ИИН"
        varchar password_hash
        enum role "patient | doctor | admin"
        tinyint is_blocked
        datetime created_at
    }
    departments {
        int id PK
        varchar name UK
        int head_doctor_id FK "NULL"
    }
    doctors {
        int id PK
        int user_id FK, UK
        varchar full_name
        varchar specialty "INDEX"
        int department_id FK
        varchar cabinet
    }
    doctor_schedules {
        int id PK
        int doctor_id FK
        tinyint weekday "1-7, UK с doctor_id"
        time time_from
        time time_to
        smallint slot_minutes
    }
    patients {
        int id PK
        int user_id FK, UK
        varchar full_name "INDEX"
        char iin UK "12 цифр"
        date birth_date
        enum gender "M | F"
        enum blood_type
        varchar phone
        varchar email
        varchar address
        text allergies
    }
    appointments {
        int id PK
        int patient_id FK
        int doctor_id FK
        datetime starts_at
        enum status "booked | done | cancelled"
        varchar reason
        datetime created_at
        datetime active_slot "UK с doctor_id"
    }
    medical_records {
        int id PK
        int patient_id FK
        int doctor_id FK
        int appointment_id FK, UK "NULL"
        datetime visit_date
        text complaints
    }
    diagnoses {
        int id PK
        int record_id FK "ON DELETE CASCADE"
        varchar icd_code "МКБ-10"
        varchar title
        tinyint is_primary
    }
    prescriptions {
        int id PK
        int record_id FK "ON DELETE CASCADE"
        varchar drug
        varchar dose
        tinyint per_day
        smallint days
    }
    login_attempts {
        int id PK
        varchar login "без FK: считаются и несуществующие логины"
        varchar ip "INDEX с attempted_at"
        datetime attempted_at
    }
```

`login_attempts` — служебная таблица для ограничения подбора пароля, со связями не участвует.
