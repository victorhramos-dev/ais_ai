-- Criar banco de dados AIS separado para conexão dedicada
CREATE DATABASE ais_messages_db;

-- Conectar ao banco principal e criar extensões
\c ais_database;

-- Extensão para UUID
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

-- Extensão para índices GIN em JSONB
CREATE EXTENSION IF NOT EXISTS "btree_gin";

-- Comentário
COMMENT ON DATABASE ais_database IS 'Sistema AIS Real-Time Processing - Porto de Santos';
