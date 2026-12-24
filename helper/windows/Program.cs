using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;
using System.Windows.Forms;

/// <summary>
/// The icon beside the clock and its window. It only starts the helper, shows
/// what the helper says and passes on what the person chooses. It is written
/// for the compiler and the .NET Framework that come with Windows (C# 5).
/// </summary>
static class Program
{
    [STAThread]
    static int Main(string[] args)
    {
        Installation installation = Installation.Read();

        if (Array.IndexOf(args, "--quit") >= 0)
        {
            return Quit(installation) ? 0 : 1;
        }

        bool isFirst;

        using (Mutex mutex = new Mutex(true, installation.Shared("running"), out isFirst))
        using (EventWaitHandle show = Signal(installation, "show"))
        using (EventWaitHandle quit = Signal(installation, "quit"))
        {
            if (!isFirst)
            {
                show.Set();

                return 0;
            }

            quit.Reset();
            Application.EnableVisualStyles();
            Application.SetCompatibleTextRenderingDefault(false);
            bool isQuiet = Array.IndexOf(args, Startup.QuietArgument) >= 0;

            using (HelperContext context = new HelperContext(installation, isQuiet, show, quit))
            {
                Application.Run(context);
            }

            // The next copy, or the installer, may start from here on.
            mutex.ReleaseMutex();
        }

        return 0;
    }

    /// <summary>Ask the running copy to quit, for the installer. True once there is none.</summary>
    static bool Quit(Installation installation)
    {
        Mutex running;

        if (!Mutex.TryOpenExisting(installation.Shared("running"), out running))
        {
            return true;
        }

        using (running)
        using (EventWaitHandle quit = Signal(installation, "quit"))
        {
            quit.Set();

            try
            {
                if (!running.WaitOne(TimeSpan.FromSeconds(30)))
                {
                    return false;
                }
            }
            catch (AbandonedMutexException)
            {
                // It ended without saying so, which also frees it.
            }

            running.ReleaseMutex();

            return true;
        }
    }

    static EventWaitHandle Signal(Installation installation, string name)
    {
        return new EventWaitHandle(false, EventResetMode.AutoReset, installation.Shared(name));
    }
}

/// <summary>What the installer wrote beside this program, and the texts.</summary>
class Installation
{
    public string Id;
    public string Name;
    public string Folder;
    Dictionary<string, object> texts;

    public static Installation Read()
    {
        string folder = AppDomain.CurrentDomain.BaseDirectory;
        Dictionary<string, object> about = Json.Read(Path.Combine(folder, "installation.json"));

        return new Installation
        {
            Id = (string)about["id"],
            Name = (string)about["name"],
            Folder = folder,
            texts = Json.Read(Path.Combine(folder, @"helper\lang\pt_PT.json")),
        };
    }

    public string Text(string key)
    {
        return ((string)texts[key]).Replace(":name", Name);
    }

    /// <summary>A name that copies of the same person can find each other by.</summary>
    public string Shared(string name)
    {
        return @"Local\" + Id + "-" + name;
    }

    public ProcessStartInfo Helper(string arguments)
    {
        ProcessStartInfo start = new ProcessStartInfo
        {
            FileName = Path.Combine(Folder, @"node\node.exe"),
            Arguments = "\"" + Path.Combine(Folder, @"helper\src\main.ts") + "\" " + arguments,
            WorkingDirectory = Folder,
            UseShellExecute = false,
        };
        // They would change how the helper itself runs.
        start.EnvironmentVariables.Remove("NODE_OPTIONS");
        start.EnvironmentVariables.Remove("NODE_PATH");

        return start;
    }
}

static class Json
{
    static readonly JavaScriptSerializer Serializer = new JavaScriptSerializer();

    public static Dictionary<string, object> Read(string file)
    {
        return Parse(File.ReadAllText(file, Encoding.UTF8));
    }

    public static Dictionary<string, object> Parse(string text)
    {
        return (Dictionary<string, object>)Serializer.DeserializeObject(text);
    }

    public static string Write(object value)
    {
        return Serializer.Serialize(value);
    }
}
