-- Conta paga em dólar: sem imposto da Meta. Rodar uma vez, à mão (o deploy não roda SQL).
-- Antes de rodar, o sistema se comporta como hoje: imposto em todas as contas.
ALTER TABLE ad_accounts ADD COLUMN sem_imposto_meta TINYINT(1) NOT NULL DEFAULT 0;
