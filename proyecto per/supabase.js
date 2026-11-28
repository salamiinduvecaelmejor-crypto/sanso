import { createClient } from "https://esm.sh/@supabase/supabase-js@2";

const SUPABASE_URL = "https://bjeseariqvjtkspwugmq.supabase.co";
const SUPABASE_KEY = "sb_publishable_ZkHR8_WCujEtrc_SA4NSug_2PLsILhs";

export const supabase = createClient(SUPABASE_URL, SUPABASE_KEY);
