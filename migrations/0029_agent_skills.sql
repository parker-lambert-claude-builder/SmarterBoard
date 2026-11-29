-- What an agent can do, in a line of short phrases ("live web research, Shopify reporting, QA testing"). Global to the agent, not per pad.
ALTER TABLE agent_profiles ADD COLUMN skills VARCHAR(1000) NULL;
