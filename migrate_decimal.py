#!/usr/bin/env python3
"""
PostgreSQL -> MongoDB migration script with Decimal -> Decimal128 support.
Requires: pip install psycopg2-binary pymongo dnspython
"""
import os
import sys
from decimal import Decimal
from datetime import datetime

import psycopg2
import psycopg2.extras
from pymongo import MongoClient
from bson.decimal128 import Decimal128
from bson.codec_options import TypeCodec, TypeRegistry, CodecOptions

# ---------- Decimal Codec ----------
class DecimalCodec(TypeCodec):
    python_type = Decimal
    bson_type = Decimal128

    def transform_python(self, value):
        return Decimal128(value)

    def transform_bson(self, value):
        return value.to_decimal()

# ---------- Config ----------
PG_URI = os.environ.get("AIVEN_POSTGRES_URI")
MONGO_URI = os.environ.get("MONGODB_URI")
MONGO_DB_NAME = os.environ.get("MONGODB_DB", "wittymart")

if not PG_URI or not MONGO_URI:
    sys.exit("Error: AIVEN_POSTGRES_URI and MONGODB_URI must be set")

# ---------- Connections ----------
print("Connecting to PostgreSQL...")
pg_conn = psycopg2.connect(PG_URI)
pg_conn.set_session(readonly=True, autocommit=True)
pg_cur = pg_conn.cursor(cursor_factory=psycopg2.extras.RealDictCursor)

print("Connecting to MongoDB...")
# Register the codec at the client level so ALL collections inherit it
decimal_codec = DecimalCodec()
type_registry = TypeRegistry([decimal_codec])
codec_options = CodecOptions(type_registry=type_registry)

mongo_client = MongoClient(MONGO_URI)
mongo_db = mongo_client.get_database(MONGO_DB_NAME, codec_options=codec_options)
print(f"Connected to MongoDB database: {MONGO_DB_NAME}")

# ---------- Get list of tables ----------
pg_cur.execute("""
    SELECT table_name
    FROM information_schema.tables
    WHERE table_schema = 'public'
      AND table_type = 'BASE TABLE'
    ORDER BY table_name
""")
tables = [row["table_name"] for row in pg_cur.fetchall()]
print(f"Found {len(tables)} tables: {', '.join(tables)}")

# Tables that can be skipped (system or migration artifacts)
SKIP_TABLES = {"pg_stat_statements", "pg_stat_statements_info", "activity_logs"}

BATCH_SIZE = 500
total_copied = 0

for table in tables:
    if table in SKIP_TABLES:
        print(f"Skipping {table}")
        continue

    print(f"Migrating {table}...")

    # Count rows first (for progress)
    pg_cur.execute(f'SELECT COUNT(*) AS c FROM "{table}"')
    total_rows = pg_cur.fetchone()["c"]
    if total_rows == 0:
        print(f"  {table}: empty, skipping")
        continue

    # Fetch all rows
    pg_cur.execute(f'SELECT * FROM "{table}"')
    rows = pg_cur.fetchall()

    collection = mongo_db[table]

    # Optional: clear destination collection first
    if os.environ.get("DROP_FIRST", "false").lower() == "true":
        collection.drop()
        print(f"  Dropped existing collection {table}")

    # Convert RealDictRow to plain dict, and let the codec handle Decimal
    docs = [dict(row) for row in rows]

    # Insert in batches
    inserted = 0
    for i in range(0, len(docs), BATCH_SIZE):
        batch = docs[i:i + BATCH_SIZE]
        try:
            result = collection.insert_many(batch, ordered=False)
            inserted += len(result.inserted_ids)
        except Exception as e:
            print(f"  ERROR inserting into {table}: {e}")
            # Continue with next table rather than aborting everything
            break

    print(f"  {table}: {inserted}/{total_rows} documents inserted")
    total_copied += inserted

print(f"\nDone. Total documents copied: {total_copied}")
pg_conn.close()
mongo_client.close()
