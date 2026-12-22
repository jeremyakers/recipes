-- Preparation used for an approximate volume conversion, empty for exact or manual weights.
ALTER TABLE ingredients ADD COLUMN IF NOT EXISTS cup_estimate VARCHAR(32) NOT NULL DEFAULT '';
